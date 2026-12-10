<?php

namespace Tests\Feature;

use App\Jobs\SendAppointmentPush;
use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Barbershop;
use App\Models\Membership;
use App\Models\MembershipRole;
use App\Models\PushSubscription;
use App\Models\Service;
use App\Models\User;
use App\Support\WebPushSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TenantMultiroleAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_primary_barber_with_additional_admin_role_can_use_management_endpoints(): void
    {
        $shop = Barbershop::factory()->create();
        $user = User::factory()->create();
        $membership = Membership::factory()->for($user)->for($shop)->create([
            'role' => Membership::ROLE_BARBER,
            'status' => Membership::STATUS_ACTIVE,
        ]);
        MembershipRole::query()->create(['membership_id' => $membership->id, 'role' => Membership::ROLE_ADMIN]);
        Barber::factory()->for($shop)->for($user)->create(['active' => true]);

        $this->actingAs($user)
            ->get(route('tenant.services.index', $shop, false))
            ->assertOk();

        $this->get(route('tenant.settings.edit', $shop, false))->assertOk();
        $this->get(route('tenant.reports.summary', $shop, false))->assertOk();
        $this->get(route('tenant.dashboard', $shop, false))
            ->assertOk()
            ->assertViewHas('businessDashboard', fn (array $dashboard): bool => $dashboard['mode'] === 'business')
            ->assertViewHas('personalDashboard', fn (array $dashboard): bool => $dashboard['mode'] === 'personal');
        $this->get(route('tenant.appointments.index', $shop, false))
            ->assertOk()
            ->assertViewHas('canManageAppointments', true)
            ->assertViewHas('barber', null);
    }

    public function test_owner_with_additional_barber_role_can_use_personal_professional_endpoints(): void
    {
        $shop = Barbershop::factory()->create();
        $user = User::factory()->create();
        $membership = Membership::factory()->for($user)->for($shop)->create([
            'role' => Membership::ROLE_OWNER,
            'status' => Membership::STATUS_ACTIVE,
        ]);
        MembershipRole::query()->create(['membership_id' => $membership->id, 'role' => Membership::ROLE_BARBER]);
        Barber::factory()->for($shop)->for($user)->create(['active' => true]);

        $this->actingAs($user)
            ->get(route('tenant.barber-services.self.edit', $shop, false))
            ->assertOk();

        $this->get(route('tenant.google-calendar.show', $shop, false))->assertOk();
        $this->postJson(route('tenant.push-subscriptions.store', $shop, false), [])->assertUnprocessable();
    }

    public function test_appointment_push_is_delivered_to_an_owner_with_additional_barber_role(): void
    {
        $shop = Barbershop::factory()->create();
        $user = User::factory()->create();
        $membership = Membership::factory()->for($user)->for($shop)->create([
            'role' => Membership::ROLE_OWNER,
            'status' => Membership::STATUS_ACTIVE,
        ]);
        MembershipRole::query()->create(['membership_id' => $membership->id, 'role' => Membership::ROLE_BARBER]);
        $barber = Barber::factory()->for($shop)->for($user)->create(['active' => true]);
        $service = Service::factory()->for($shop)->create();
        $appointment = Appointment::factory()->for($shop)->for($barber)->for($service)->create();
        $subscription = PushSubscription::factory()->for($user)->create();
        $sender = $this->mock(WebPushSender::class);
        $sender->shouldReceive('send')->once()->withArgs(fn (PushSubscription $sentSubscription, array $payload): bool => $sentSubscription->is($subscription)
            && $payload['title'] === 'Nueva cita asignada');

        (new SendAppointmentPush($appointment->id, $user->id, $user->id + 1, 'assigned'))->handle($sender);
    }

    public function test_inactive_additional_role_and_membership_in_another_tenant_do_not_grant_access(): void
    {
        $shop = Barbershop::factory()->create();
        $otherShop = Barbershop::factory()->create();
        $user = User::factory()->create();
        $inactiveMembership = Membership::factory()->for($user)->for($shop)->create([
            'role' => Membership::ROLE_BARBER,
            'status' => Membership::STATUS_INACTIVE,
        ]);
        MembershipRole::query()->create(['membership_id' => $inactiveMembership->id, 'role' => Membership::ROLE_ADMIN]);
        Membership::factory()->for($user)->for($otherShop)->create([
            'role' => Membership::ROLE_ADMIN,
            'status' => Membership::STATUS_ACTIVE,
        ]);

        $this->actingAs($user)
            ->get(route('tenant.dashboard', $shop, false))
            ->assertForbidden();

        $this->get(route('tenant.services.index', $shop, false))->assertForbidden();
    }
}
