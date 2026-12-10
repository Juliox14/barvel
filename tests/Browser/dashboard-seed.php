<?php

use App\Models\Appointment;
use App\Models\Barber;
use App\Models\BarberAvailability;
use App\Models\Barbershop;
use App\Models\Customer;
use App\Models\Membership;
use App\Models\Service;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;

require __DIR__.'/../../vendor/autoload.php';

$state = getenv('BARVEL_BROWSER_STATE_DIR');
if (getenv('APP_ENV') !== 'testing' || ! is_string($state) || ! is_file($state.'/browser-test-state') || getenv('DB_DATABASE') !== $state.'/database.sqlite') {
    throw new RuntimeException('Dashboard fixtures require an isolated browser-test database.');
}

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (in_array('--seed', $argv ?? [], true)) {
    $scenario = getenv('BARVEL_DASHBOARD_SCENARIO') ?: 'next';
    if (! in_array($scenario, ['before', 'next', 'current', 'finished', 'off', 'zero', 'multiple', 'stale'], true)) {
        throw new InvalidArgumentException('Unknown dashboard browser scenario.');
    }
    $hour = match ($scenario) {
        'before' => 8,
        'finished' => 18,
        default => 10,
    };
    $clock = CarbonImmutable::now('UTC')->next('Monday')->setTime($hour, $scenario === 'finished' ? 30 : 0);
    $date = $clock->toDateString();
    file_put_contents($state.'/dashboard-clock', $clock->toIso8601String());
    CarbonImmutable::setTestNow($clock);
    Queue::fake();

    $barbershop = Barbershop::query()->where('slug', 'weekly-browser-test')->firstOrFail();
    $barbershop->update(['timezone' => 'UTC']);
    Appointment::query()->where('barbershop_id', $barbershop->id)->delete();
    $service = Service::query()->firstOrCreate(
        ['barbershop_id' => $barbershop->id, 'name' => 'Dashboard test service'],
        ['description' => null, 'price' => '45.00', 'duration_minutes' => 30, 'active' => true],
    );
    $owner = User::query()->where('email', 'weekly@example.test')->firstOrFail();
    if (getenv('BARVEL_DASHBOARD_MULTIROLE') === '1') {
        Membership::query()->whereBelongsTo($barbershop)->whereBelongsTo($owner)->firstOrFail()
            ->additionalRoles()->create(['role' => Membership::ROLE_BARBER]);
    }
    $ownerBarber = Barber::query()->firstOrCreate(
        ['barbershop_id' => $barbershop->id, 'user_id' => $owner->id],
        ['display_name' => 'Owner barber profile', 'active' => true],
    );
    $ownerBarber->services()->syncWithoutDetaching([$service->id]);

    $barberUser = User::query()->firstOrCreate(
        ['email' => 'dashboard.barber@example.test'],
        ['name' => 'Browser dashboard barber', 'email_verified_at' => now(), 'password' => Hash::make('Browser-test-password!42')],
    );
    Membership::query()->firstOrCreate(
        ['user_id' => $barberUser->id, 'barbershop_id' => $barbershop->id],
        ['role' => Membership::ROLE_BARBER, 'status' => Membership::STATUS_ACTIVE],
    );
    $barber = Barber::query()->firstOrCreate(
        ['barbershop_id' => $barbershop->id, 'user_id' => $barberUser->id],
        ['display_name' => 'Browser dashboard barber', 'active' => true],
    );
    $barber->services()->syncWithoutDetaching([$service->id]);

    foreach ([$ownerBarber, $barber] as $scheduledBarber) {
        foreach ([1, 2] as $weekday) {
            BarberAvailability::factory()->for($scheduledBarber)->create([
                'weekday' => $weekday, 'starts_at' => '09:00', 'ends_at' => '18:00',
                'active' => $scenario !== 'off' || $weekday !== 1,
            ]);
        }
    }
    $outsideBarber = $barbershop->barbers()->where('display_name', 'Second test barber')->firstOrFail();
    BarberAvailability::factory()->for($outsideBarber)->create([
        'weekday' => 1, 'starts_at' => '09:00', 'ends_at' => '10:00', 'active' => true,
    ]);

    $rows = match ($scenario) {
        'before', 'zero', 'off', 'finished' => [],
        'stale' => [[$barber, 'Personal elapsed customer', '08:00', '08:30', Appointment::STATUS_SCHEDULED]],
        'current' => [
            [$ownerBarber, 'Owner current customer', '09:45', '10:15', Appointment::STATUS_SCHEDULED],
            [$barber, 'Personal current customer', '09:45', '10:15', Appointment::STATUS_SCHEDULED],
        ],
        'multiple' => [
            [$barber, 'Personal elapsed customer', '08:00', '08:30', Appointment::STATUS_SCHEDULED],
            [$barber, 'Personal completed customer', '08:30', '09:00', Appointment::STATUS_COMPLETED],
            [$barber, 'Personal current customer', '09:45', '10:15', Appointment::STATUS_SCHEDULED],
            [$barber, 'Personal next customer', '11:00', '11:30', Appointment::STATUS_SCHEDULED],
            [$barber, 'Personal cancelled customer', '12:00', '12:30', Appointment::STATUS_CANCELLED],
            [$barber, 'Personal absent customer', '13:00', '13:30', Appointment::STATUS_NO_SHOW],
        ],
        default => [
            [$ownerBarber, 'Owner next customer', '12:00', '12:30', Appointment::STATUS_SCHEDULED],
            [$barber, 'Personal next customer', '12:00', '12:30', Appointment::STATUS_SCHEDULED],
        ],
    };
    foreach ($rows as [$assignedBarber, $customerName, $start, $end, $status]) {
        $customer = Customer::factory()->for($barbershop)->create(['name' => $customerName]);
        Appointment::factory()->for($barbershop)->for($assignedBarber)->for($service)->for($customer)->create([
            'starts_at' => $date.' '.$start.':00',
            'ends_at' => $date.' '.$end.':00',
            'status' => $status, 'price' => '45.00',
        ]);
    }
    if ($scenario === 'multiple') {
        $barber->googleCalendarConnection()->create([
            'access_token' => 'browser-fixture-access-token',
            'refresh_token' => 'browser-fixture-refresh-token',
            'token_expires_at' => now()->addHour(),
            'connected_at' => now(),
            'google_calendar_id' => 'primary',
            'sync_status' => 'connected',
        ]);
    }

    echo json_encode(['scenario' => $scenario, 'now' => $clock->toIso8601String(), 'date' => $date, 'next_working_date' => $clock->addDay()->toDateString()], JSON_THROW_ON_ERROR).PHP_EOL;
}
