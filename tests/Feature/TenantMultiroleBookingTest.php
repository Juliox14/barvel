<?php

namespace Tests\Feature;

use App\Models\Barber;
use App\Models\BarberAvailability;
use App\Models\Barbershop;
use App\Models\BusinessHour;
use App\Models\Customer;
use App\Models\Membership;
use App\Models\MembershipRole;
use App\Models\Service;
use App\Models\User;
use App\Support\AppointmentScheduler;
use App\Support\PublicBookingAvailability;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class TenantMultiroleBookingTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_and_admin_with_effective_barber_role_are_bookable(): void
    {
        $this->travelTo('2026-10-04 08:00:00 America/Mexico_City');
        [$shop, $service] = $this->bookingContext();
        $owner = $this->createBookableBarber($shop, Membership::ROLE_OWNER, true);
        $admin = $this->createBookableBarber($shop, Membership::ROLE_ADMIN, true);

        foreach ([$owner, $admin] as $barber) {
            $slots = app(PublicBookingAvailability::class)->slots($shop, $service, '2026-10-05', $barber->id);
            $this->assertSame([$barber->id, $barber->id, $barber->id], array_column($slots, 'barber_id'));
        }

        $appointment = app(AppointmentScheduler::class)->schedule(
            $shop,
            $owner,
            $service,
            null,
            Carbon::parse('2026-10-05 10:00:00', $shop->timezone),
        );

        $this->assertSame($owner->id, $appointment->barber_id);
        $this->assertDatabaseCount('appointments', 1);
    }

    public function test_profile_without_active_effective_barber_membership_cannot_be_booked(): void
    {
        $this->travelTo('2026-10-04 08:00:00 America/Mexico_City');
        [$shop, $service] = $this->bookingContext();
        $cases = [
            'non-barber role' => [Membership::ROLE_ADMIN, Membership::STATUS_ACTIVE, false],
            'inactive membership' => [Membership::ROLE_BARBER, Membership::STATUS_INACTIVE, false],
            'inactive profile' => [Membership::ROLE_BARBER, Membership::STATUS_ACTIVE, true],
        ];

        foreach ($cases as $case => [$role, $status, $inactiveProfile]) {
            $barber = $this->createBookableBarber($shop, $role, false, $status);
            if ($inactiveProfile) {
                $barber->update(['active' => false]);
            }

            $this->assertSame([], app(PublicBookingAvailability::class)->slots($shop, $service, '2026-10-05', $barber->id), $case);
            try {
                app(AppointmentScheduler::class)->schedule(
                    $shop,
                    $barber,
                    $service,
                    null,
                    Carbon::parse('2026-10-05 10:00:00', $shop->timezone),
                );
                $this->fail('Expected '.$case.' to be rejected.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('barber', $exception->errors(), $case);
            }
        }

        $this->assertDatabaseCount('appointments', 0);
    }

    public function test_public_booking_draft_cannot_be_confirmed_after_barber_role_withdrawal(): void
    {
        $this->travelTo('2026-10-04 08:00:00 America/Mexico_City');
        [$shop, $service] = $this->bookingContext();
        $barber = $this->createBookableBarber($shop, Membership::ROLE_BARBER, false);
        $customerUser = User::factory()->create();
        Customer::factory()->for($shop)->for($customerUser)->create();
        $this->actingAs($customerUser);
        $summary = $this->postJson(route('public.booking.summary', $shop), [
            'service_id' => $service->id,
            'barber_id' => (string) $barber->id,
            'slot' => $barber->id.'|2026-10-05T10:00',
            'name' => $customerUser->name,
            'email' => $customerUser->email,
        ])->assertOk();
        $cookie = $summary->getCookie(config('session.cookie'));
        $this->withCredentials()->withCookie($cookie->getName(), $cookie->getValue());
        $membership = Membership::query()->where('barbershop_id', $shop->id)->where('user_id', $barber->user_id)->firstOrFail();
        MembershipRole::query()->where('membership_id', $membership->id)->where('role', Membership::ROLE_BARBER)->delete();
        $barber->update(['active' => false]);

        $this->postJson(route('public.booking.store', $shop), ['draft_id' => $summary->json('draft_id')])
            ->assertUnprocessable()->assertJsonValidationErrors('slot');

        $this->assertDatabaseCount('appointments', 0);
        $this->assertDatabaseCount('customers', 1);
        $this->assertDatabaseHas('barbers', ['id' => $barber->id, 'active' => false]);
    }

    public function test_barber_membership_in_another_tenant_does_not_make_a_profile_bookable(): void
    {
        $this->travelTo('2026-10-04 08:00:00 America/Mexico_City');
        [$shop, $service] = $this->bookingContext();
        $otherShop = Barbershop::factory()->create();
        $user = User::factory()->create();
        Membership::factory()->for($user)->for($otherShop)->create(['role' => Membership::ROLE_BARBER]);
        $barber = Barber::query()->create([
            'barbershop_id' => $shop->id,
            'user_id' => $user->id,
            'display_name' => 'Foreign member',
            'active' => true,
        ]);
        BarberAvailability::factory()->for($barber)->create([
            'weekday' => BusinessHour::WEEKDAY_MONDAY,
            'starts_at' => '10:00',
            'ends_at' => '11:00',
            'active' => true,
        ]);
        $barber->services()->syncWithoutDetaching([$service->id]);

        $this->assertSame([], app(PublicBookingAvailability::class)->slots($shop, $service, '2026-10-05'));
        try {
            app(AppointmentScheduler::class)->schedule(
                $shop,
                $barber,
                $service,
                null,
                Carbon::parse('2026-10-05 10:00:00', $shop->timezone),
            );
            $this->fail('Expected a membership in another tenant to be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('barber', $exception->errors());
        }

        $this->assertDatabaseCount('appointments', 0);
    }

    public function test_stale_barber_instance_cannot_be_scheduled_after_role_withdrawal_while_profile_remains_active(): void
    {
        $this->travelTo('2026-10-04 08:00:00 America/Mexico_City');
        [$shop, $service] = $this->bookingContext();
        $barber = $this->createBookableBarber($shop, Membership::ROLE_ADMIN, true);
        $staleBarber = Barber::query()->findOrFail($barber->id);
        $membership = Membership::query()->where('barbershop_id', $shop->id)->where('user_id', $barber->user_id)->firstOrFail();
        MembershipRole::query()->where('membership_id', $membership->id)->where('role', Membership::ROLE_BARBER)->delete();

        try {
            app(AppointmentScheduler::class)->schedule(
                $shop,
                $staleBarber,
                $service,
                null,
                Carbon::parse('2026-10-05 10:00:00', $shop->timezone),
            );
            $this->fail('Expected the withdrawn barber role to block scheduling.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('barber', $exception->errors());
        }

        $this->assertDatabaseCount('appointments', 0);
        $this->assertDatabaseHas('barbers', ['id' => $barber->id, 'active' => true]);
    }

    /** @return array{Barbershop, Service} */
    private function bookingContext(): array
    {
        $shop = Barbershop::factory()->create(['timezone' => 'America/Mexico_City']);
        $service = Service::factory()->for($shop)->create(['duration_minutes' => 30, 'active' => true]);
        BusinessHour::factory()->for($shop)->create([
            'weekday' => BusinessHour::WEEKDAY_MONDAY,
            'opens_at' => '10:00',
            'closes_at' => '11:00',
            'closed' => false,
        ]);

        return [$shop, $service];
    }

    private function createBookableBarber(
        Barbershop $shop,
        string $primaryRole,
        bool $hasBarberRole,
        string $status = Membership::STATUS_ACTIVE,
    ): Barber {
        $user = User::factory()->create();
        $membership = Membership::factory()->for($user)->for($shop)->create([
            'role' => $primaryRole,
            'status' => $status,
        ]);
        if ($hasBarberRole && $primaryRole !== Membership::ROLE_BARBER) {
            MembershipRole::query()->create(['membership_id' => $membership->id, 'role' => Membership::ROLE_BARBER]);
        }
        $barber = Barber::factory()->for($user)->for($shop)->create();
        BarberAvailability::factory()->for($barber)->create([
            'weekday' => BusinessHour::WEEKDAY_MONDAY,
            'starts_at' => '10:00',
            'ends_at' => '11:00',
            'active' => true,
        ]);
        $barber->services()->syncWithoutDetaching([$shop->services()->firstOrFail()->id]);

        return $barber;
    }
}
