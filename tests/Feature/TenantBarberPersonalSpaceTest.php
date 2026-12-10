<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Barber;
use App\Models\BarberAvailability;
use App\Models\Barbershop;
use App\Models\BusinessHour;
use App\Models\Customer;
use App\Models\Membership;
use App\Models\Service;
use App\Models\User;
use App\Support\WeeklyBarberAvailability;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TenantBarberPersonalSpaceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_owner_with_barber_role_sees_only_their_personal_appointments(): void
    {
        $barbershop = Barbershop::factory()->create();
        [$ownerBarber, $barber] = $this->barberMember($barbershop, Membership::ROLE_OWNER);
        [, $otherBarber] = $this->barberMember($barbershop);
        [$service, $customer] = $this->serviceAndCustomer($barbershop, $barber);
        [$otherService, $otherCustomer] = $this->serviceAndCustomer($barbershop, $otherBarber);
        $ownAppointment = $this->appointment($barbershop, $barber, $service, $customer);
        $otherAppointment = $this->appointment($barbershop, $otherBarber, $otherService, $otherCustomer);

        $response = $this->actingAs($ownerBarber)
            ->get(route('tenant.personal.appointments.index', ['barbershop' => $barbershop, 'date' => '2026-10-05', 'view' => 'week', 'role' => 'admin', 'barber_id' => $otherBarber->id], false))
            ->assertOk()
            ->assertViewHas('personalSpace', true)
            ->assertViewHas('canManageAppointments', false)
            ->assertViewHas('appointments', fn ($appointments): bool => $appointments->modelKeys() === [$ownAppointment->id])
            ->assertViewHas('agenda', fn (array $agenda): bool => array_column($agenda['appointments'], 'id') === [$ownAppointment->id]
                && $agenda['view'] === 'week'
                && $agenda['permissions']['manage'] === false
                && $agenda['barbers'][0]['id'] === $barber->id
                && $agenda['appointments'][0]['urls']['cancel'] === route('tenant.personal.appointments.cancel', [$barbershop, $ownAppointment], false));

        $this->assertTrue(str_contains($response->getContent(), 'action="'.route('tenant.personal.appointments.store', $barbershop, false).'"'), 'The create form must submit to the personal agenda.');
        $this->assertFalse(str_contains($response->getContent(), 'name="barber_id"'), 'The personal agenda must not render a barber input.');
        $this->assertDatabaseHas('appointments', ['id' => $otherAppointment->id, 'barber_id' => $otherBarber->id]);
    }

    public function test_admin_with_barber_role_also_uses_the_personal_scope(): void
    {
        $barbershop = Barbershop::factory()->create();
        [$adminBarber, $barber] = $this->barberMember($barbershop, Membership::ROLE_ADMIN);
        [, $otherBarber] = $this->barberMember($barbershop);
        [$service, $customer] = $this->serviceAndCustomer($barbershop, $barber);
        [$otherService, $otherCustomer] = $this->serviceAndCustomer($barbershop, $otherBarber);
        $ownAppointment = $this->appointment($barbershop, $barber, $service, $customer);
        $this->appointment($barbershop, $otherBarber, $otherService, $otherCustomer);

        $this->actingAs($adminBarber)
            ->get(route('tenant.personal.appointments.index', ['barbershop' => $barbershop, 'date' => '2026-10-05'], false))
            ->assertOk()
            ->assertViewHas('canManageAppointments', false)
            ->assertViewHas('appointments', fn ($appointments): bool => $appointments->modelKeys() === [$ownAppointment->id]);
    }

    public function test_personal_appointment_creation_uses_own_barber_and_rejects_a_forged_barber_id(): void
    {
        $this->travelTo('2026-10-04 08:00:00 America/Mexico_City');
        $barbershop = Barbershop::factory()->create(['timezone' => 'America/Mexico_City']);
        [$ownerBarber, $barber] = $this->barberMember($barbershop, Membership::ROLE_OWNER);
        [, $otherBarber] = $this->barberMember($barbershop);
        [$service, $customer] = $this->serviceAndCustomer($barbershop, $barber);
        $this->businessHoursAndAvailability($barbershop, $barber);

        $this->actingAs($ownerBarber)
            ->postJson(route('tenant.personal.appointments.store', $barbershop, false), [
                'barber_id' => $otherBarber->id,
                'service_id' => $service->id,
                'customer_id' => $customer->id,
                'starts_at' => '2026-10-05T11:00',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('barber_id');

        $this->assertDatabaseCount('appointments', 0);

        $this->actingAs($ownerBarber)
            ->postJson(route('tenant.personal.appointments.store', $barbershop, false), [
                'service_id' => $service->id,
                'customer_id' => $customer->id,
                'starts_at' => '2026-10-05T11:00',
            ])
            ->assertCreated();

        $this->assertDatabaseHas('appointments', [
            'barbershop_id' => $barbershop->id,
            'barber_id' => $barber->id,
            'service_id' => $service->id,
            'customer_id' => $customer->id,
            'starts_at' => '2026-10-05 11:00:00',
            'status' => Appointment::STATUS_SCHEDULED,
        ]);
    }

    public function test_personal_appointment_writes_cannot_target_another_barbers_or_tenants_appointments(): void
    {
        $this->travelTo('2026-10-05 10:01:00 America/Mexico_City');
        $barbershop = Barbershop::factory()->create(['timezone' => 'America/Mexico_City']);
        $otherBarbershop = Barbershop::factory()->create(['timezone' => 'America/Mexico_City']);
        [$ownerBarber, $barber] = $this->barberMember($barbershop, Membership::ROLE_OWNER);
        [, $otherBarber] = $this->barberMember($barbershop);
        [, $foreignBarber] = $this->barberMember($otherBarbershop);
        [$service, $customer] = $this->serviceAndCustomer($barbershop, $barber);
        [$otherService, $otherCustomer] = $this->serviceAndCustomer($barbershop, $otherBarber);
        [$foreignService, $foreignCustomer] = $this->serviceAndCustomer($otherBarbershop, $foreignBarber);
        $this->businessHoursAndAvailability($barbershop, $barber);
        $ownAppointment = $this->appointment($barbershop, $barber, $service, $customer, '2026-10-05 10:00:00');
        $otherAppointment = $this->appointment($barbershop, $otherBarber, $otherService, $otherCustomer);
        $foreignAppointment = $this->appointment($otherBarbershop, $foreignBarber, $foreignService, $foreignCustomer);

        foreach ([$otherAppointment, $foreignAppointment] as $unauthorizedAppointment) {
            $this->actingAs($ownerBarber)
                ->postJson(route('tenant.personal.appointments.cancel', [$barbershop, $unauthorizedAppointment], false))
                ->assertNotFound();
        }

        $this->assertDatabaseHas('appointments', ['id' => $otherAppointment->id, 'status' => Appointment::STATUS_SCHEDULED]);
        $this->assertDatabaseHas('appointments', ['id' => $foreignAppointment->id, 'status' => Appointment::STATUS_SCHEDULED]);

        $this->actingAs($ownerBarber)
            ->putJson(route('tenant.personal.appointments.reschedule', [$barbershop, $ownAppointment], false), [
                'barber_id' => $otherBarber->id,
                'starts_at' => '2026-10-05T12:00',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('barber_id');
        $this->assertDatabaseHas('appointments', ['id' => $ownAppointment->id, 'barber_id' => $barber->id, 'starts_at' => '2026-10-05 10:00:00']);

        $this->actingAs($ownerBarber)
            ->putJson(route('tenant.personal.appointments.reschedule', [$barbershop, $ownAppointment], false), [
                'starts_at' => '2026-10-05T12:00',
            ])
            ->assertOk();
        $this->assertDatabaseHas('appointments', ['id' => $ownAppointment->id, 'barber_id' => $barber->id, 'starts_at' => '2026-10-05 12:00:00']);

        $completeAppointment = $this->appointment($barbershop, $barber, $service, $customer, '2026-10-05 10:00:00');
        $this->actingAs($ownerBarber)
            ->postJson(route('tenant.personal.appointments.complete', [$barbershop, $completeAppointment], false))
            ->assertOk();
        $this->assertDatabaseHas('appointments', ['id' => $completeAppointment->id, 'status' => Appointment::STATUS_COMPLETED]);

        $noShowAppointment = $this->appointment($barbershop, $barber, $service, $customer, '2026-10-05 10:00:00');
        $this->actingAs($ownerBarber)
            ->postJson(route('tenant.personal.appointments.no-show', [$barbershop, $noShowAppointment], false))
            ->assertOk();
        $this->assertDatabaseHas('appointments', ['id' => $noShowAppointment->id, 'status' => Appointment::STATUS_NO_SHOW]);

        $cancelAppointment = $this->appointment($barbershop, $barber, $service, $customer, '2026-10-05 14:00:00');
        $this->actingAs($ownerBarber)
            ->postJson(route('tenant.personal.appointments.cancel', [$barbershop, $cancelAppointment], false))
            ->assertOk();
        $this->assertDatabaseHas('appointments', ['id' => $cancelAppointment->id, 'status' => Appointment::STATUS_CANCELLED]);
    }

    public function test_owner_with_barber_role_can_manage_only_own_availability_with_existing_rules(): void
    {
        $barbershop = Barbershop::factory()->create();
        [$ownerBarber, $barber] = $this->barberMember($barbershop, Membership::ROLE_OWNER);
        [, $otherBarber] = $this->barberMember($barbershop);
        BusinessHour::factory()->for($barbershop)->create([
            'weekday' => BusinessHour::WEEKDAY_MONDAY,
            'opens_at' => '09:00',
            'closes_at' => '18:00',
            'closed' => false,
        ]);
        $otherAvailability = BarberAvailability::factory()->for($otherBarber)->create([
            'weekday' => BusinessHour::WEEKDAY_MONDAY,
            'starts_at' => '09:00',
            'ends_at' => '17:00',
        ]);

        $response = $this->actingAs($ownerBarber)
            ->get(route('tenant.personal.availability.index', ['barbershop' => $barbershop, 'barber_id' => $otherBarber->id, 'role' => 'admin'], false))
            ->assertOk()
            ->assertViewHas('personalSpace', true)
            ->assertViewHas('canManageMembers', false)
            ->assertViewHas('barbers', fn ($barbers): bool => $barbers->modelKeys() === [$barber->id])
            ->assertViewHas('weekly', fn (array $weekly): bool => count($weekly['barbers']) === 1 && $weekly['barbers'][0]['id'] === $barber->id);
        $this->assertTrue(str_contains(str_replace('\\/', '/', $response->getContent()), route('tenant.personal.availability.partial', $barbershop, false)), 'The editor must post partial saves to personal availability.');
        $this->assertFalse(str_contains($response->getContent(), 'Copiar horario de otro barbero'), 'A personal editor must not expose team copy actions.');

        $this->actingAs($ownerBarber)
            ->post(route('tenant.personal.availability.store', $barbershop, false), [
                'weekday' => BusinessHour::WEEKDAY_MONDAY,
                'starts_at' => '10:00',
                'ends_at' => '17:00',
            ])
            ->assertRedirect(route('tenant.personal.availability.index', $barbershop, false));
        $this->assertDatabaseHas('barber_availabilities', [
            'barber_id' => $barber->id,
            'weekday' => BusinessHour::WEEKDAY_MONDAY,
            'starts_at' => '10:00',
        ]);

        BusinessHour::factory()->for($barbershop)->create([
            'weekday' => BusinessHour::WEEKDAY_TUESDAY,
            'opens_at' => '10:00',
            'closes_at' => '18:00',
            'closed' => false,
        ]);
        $this->actingAs($ownerBarber)
            ->from(route('tenant.personal.availability.index', $barbershop, false))
            ->post(route('tenant.personal.availability.store', $barbershop, false), [
                'weekday' => BusinessHour::WEEKDAY_TUESDAY,
                'starts_at' => '09:00',
                'ends_at' => '17:00',
            ])
            ->assertRedirect(route('tenant.personal.availability.index', $barbershop, false))
            ->assertSessionHasErrors('starts_at');
        $this->assertDatabaseMissing('barber_availabilities', [
            'barber_id' => $barber->id,
            'weekday' => BusinessHour::WEEKDAY_TUESDAY,
        ]);

        $this->actingAs($ownerBarber)
            ->from(route('tenant.personal.availability.index', $barbershop, false))
            ->post(route('tenant.personal.availability.store', $barbershop, false), [
                'barber_id' => $otherBarber->id,
                'weekday' => BusinessHour::WEEKDAY_MONDAY,
                'starts_at' => '11:00',
                'ends_at' => '16:00',
            ])
            ->assertRedirect(route('tenant.personal.availability.index', $barbershop, false))
            ->assertSessionHasErrors('barber_id');
        $this->assertDatabaseHas('barber_availabilities', ['id' => $otherAvailability->id, 'starts_at' => '09:00']);

        $this->actingAs($ownerBarber)
            ->put(route('tenant.personal.availability.update', [$barbershop, $otherAvailability], false), [
                'weekday' => BusinessHour::WEEKDAY_MONDAY,
                'starts_at' => '11:00',
                'ends_at' => '16:00',
                'active' => false,
            ])
            ->assertNotFound();
        $this->assertDatabaseHas('barber_availabilities', ['id' => $otherAvailability->id, 'starts_at' => '09:00', 'active' => true]);

        $ownMatrix = app(WeeklyBarberAvailability::class)->matrix($barbershop, $barber);
        $rows = [[
            'barber_id' => $barber->id,
            'weekday' => BusinessHour::WEEKDAY_MONDAY,
            'status' => 'available',
            'starts_at' => '09:30',
            'ends_at' => '17:30',
        ], [
            'barber_id' => $barber->id,
            'weekday' => BusinessHour::WEEKDAY_TUESDAY,
            'status' => 'off',
            'starts_at' => '',
            'ends_at' => '',
        ]];
        $this->actingAs($ownerBarber)
            ->putJson(route('tenant.personal.availability.week', $barbershop, false), [
                'version' => $ownMatrix['version'],
                'rows' => $rows,
            ])
            ->assertOk();
        $this->assertDatabaseHas('barber_availabilities', ['barber_id' => $barber->id, 'weekday' => BusinessHour::WEEKDAY_MONDAY, 'starts_at' => '09:30']);

        $ownMatrix = app(WeeklyBarberAvailability::class)->matrix($barbershop, $barber);
        $this->actingAs($ownerBarber)
            ->putJson(route('tenant.personal.availability.week', $barbershop, false), [
                'version' => $ownMatrix['version'],
                'rows' => [...$rows, [
                    'barber_id' => $otherBarber->id,
                    'weekday' => BusinessHour::WEEKDAY_MONDAY,
                    'status' => 'off',
                    'starts_at' => '',
                    'ends_at' => '',
                ]],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('rows');
        $this->assertDatabaseHas('barber_availabilities', ['id' => $otherAvailability->id, 'starts_at' => '09:00', 'active' => true]);

        $ownMatrix = app(WeeklyBarberAvailability::class)->matrix($barbershop, $barber);
        $this->actingAs($ownerBarber)
            ->putJson(route('tenant.personal.availability.partial', $barbershop, false), [
                'version' => $ownMatrix['version'],
                'rows' => [[
                    'barber_id' => $otherBarber->id,
                    'weekday' => BusinessHour::WEEKDAY_MONDAY,
                    'status' => 'off',
                    'starts_at' => '',
                    'ends_at' => '',
                ]],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('rows');
        $this->assertDatabaseHas('barber_availabilities', ['id' => $otherAvailability->id, 'starts_at' => '09:00', 'active' => true]);
    }

    public function test_personal_weekly_availability_preserves_pending_appointment_protection(): void
    {
        $this->travelTo('2026-10-04 08:00:00 America/Mexico_City');
        $barbershop = Barbershop::factory()->create(['timezone' => 'America/Mexico_City']);
        [$ownerBarber, $barber] = $this->barberMember($barbershop, Membership::ROLE_OWNER);
        [$service, $customer] = $this->serviceAndCustomer($barbershop, $barber);
        $this->businessHoursAndAvailability($barbershop, $barber);
        $appointment = $this->appointment($barbershop, $barber, $service, $customer, '2026-10-05 10:00:00');
        $weekly = app(WeeklyBarberAvailability::class)->matrix($barbershop, $barber);

        $this->actingAs($ownerBarber)
            ->putJson(route('tenant.personal.availability.week', $barbershop, false), [
                'version' => $weekly['version'],
                'rows' => [[
                    'barber_id' => $barber->id,
                    'weekday' => BusinessHour::WEEKDAY_MONDAY,
                    'status' => 'off',
                    'starts_at' => '',
                    'ends_at' => '',
                ]],
            ])
            ->assertStatus(409)
            ->assertJsonStructure(['conflicts', 'confirmation']);

        $this->assertDatabaseHas('appointments', ['id' => $appointment->id, 'status' => Appointment::STATUS_SCHEDULED]);
        $this->assertDatabaseHas('barber_availabilities', [
            'barber_id' => $barber->id,
            'weekday' => BusinessHour::WEEKDAY_MONDAY,
            'starts_at' => '09:00',
            'ends_at' => '18:00',
            'active' => true,
        ]);
    }

    public function test_professional_profile_form_uses_the_actors_profile_even_for_a_manager(): void
    {
        $barbershop = Barbershop::factory()->create();
        [$manager, $barber] = $this->barberMember($barbershop, Membership::ROLE_ADMIN);
        [, $otherBarber] = $this->barberMember($barbershop);
        $otherBarber->update(['display_name' => 'Profesional de otra persona']);
        $url = route('tenant.personal.profile.edit', ['barbershop' => $barbershop, 'barber_id' => $otherBarber->id]);

        $this->actingAs($manager)->get($url)
            ->assertOk()
            ->assertSee('Mi perfil profesional')
            ->assertSee($barber->display_name)
            ->assertSee('action="'.route('tenant.personal.profile.update', $barbershop).'"', false)
            ->assertDontSee('Profesional de otra persona')
            ->assertDontSee('name="barber_id"', false);

        $barber->update(['active' => false]);
        $this->actingAs($manager)->get($url)->assertForbidden();
    }

    public function test_personal_profile_update_changes_only_display_name_and_rejects_privileged_fields(): void
    {
        $barbershop = Barbershop::factory()->create();
        [$ownerBarber, $barber] = $this->barberMember($barbershop, Membership::ROLE_OWNER);
        $originalUserId = $barber->user_id;
        $originalShopId = $barber->barbershop_id;

        $this->actingAs($ownerBarber)
            ->from(route('tenant.personal.profile.update', $barbershop, false))
            ->put(route('tenant.personal.profile.update', $barbershop, false), ['display_name' => 'Nombre profesional'])
            ->assertRedirect(route('tenant.personal.profile.update', $barbershop, false))
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('barbers', ['id' => $barber->id, 'display_name' => 'Nombre profesional']);

        $this->actingAs($ownerBarber)
            ->from(route('tenant.personal.profile.update', $barbershop, false))
            ->put(route('tenant.personal.profile.update', $barbershop, false), [
                'display_name' => 'No debe guardarse',
                'active' => false,
                'user_id' => User::factory()->create()->id,
                'barbershop_id' => Barbershop::factory()->create()->id,
                'role' => Membership::ROLE_ADMIN,
                'roles' => [Membership::ROLE_ADMIN],
            ])
            ->assertRedirect(route('tenant.personal.profile.update', $barbershop, false))
            ->assertSessionHasErrors(['active', 'user_id', 'barbershop_id', 'role', 'roles']);

        $this->assertDatabaseHas('barbers', [
            'id' => $barber->id,
            'display_name' => 'Nombre profesional',
            'active' => true,
            'user_id' => $originalUserId,
            'barbershop_id' => $originalShopId,
        ]);
        $this->assertDatabaseHas('memberships', ['user_id' => $originalUserId, 'barbershop_id' => $originalShopId, 'role' => Membership::ROLE_OWNER]);
        $this->assertDatabaseHas('membership_roles', ['membership_id' => Membership::query()->where('user_id', $originalUserId)->where('barbershop_id', $originalShopId)->value('id'), 'role' => Membership::ROLE_BARBER]);
        $this->assertDatabaseCount('membership_roles', 1);
    }

    public function test_nonbarber_inactive_profile_and_cross_tenant_users_cannot_use_personal_routes(): void
    {
        $barbershop = Barbershop::factory()->create();
        $otherBarbershop = Barbershop::factory()->create();
        $owner = User::factory()->create();
        Membership::factory()->for($owner)->for($barbershop)->create(['role' => Membership::ROLE_OWNER]);
        $inactiveUser = User::factory()->create();
        Membership::factory()->for($inactiveUser)->for($barbershop)->create(['role' => Membership::ROLE_BARBER]);
        Barber::factory()->for($barbershop)->for($inactiveUser, 'user')->create(['active' => false]);
        [$otherOwner, $otherBarber] = $this->barberMember($otherBarbershop, Membership::ROLE_OWNER);

        foreach (['tenant.personal.appointments.index', 'tenant.personal.availability.index'] as $routeName) {
            $this->actingAs($owner)
                ->get(route($routeName, $barbershop, false))
                ->assertForbidden();
            $this->actingAs($inactiveUser)
                ->get(route($routeName, $barbershop, false))
                ->assertNotFound();
        }

        $this->actingAs($inactiveUser)
            ->put(route('tenant.personal.profile.update', $barbershop, false), ['display_name' => 'No activa'])
            ->assertForbidden();

        $this->actingAs($otherOwner)
            ->get(route('tenant.personal.appointments.index', $barbershop, false))
            ->assertForbidden();
        $this->assertDatabaseHas('barbers', ['id' => $otherBarber->id, 'active' => true]);
    }

    /** @return array{User, Barber} */
    private function barberMember(Barbershop $barbershop, string $primaryRole = Membership::ROLE_BARBER): array
    {
        $user = User::factory()->create();
        $membership = Membership::factory()->for($user)->for($barbershop)->create(['role' => $primaryRole]);
        if ($primaryRole !== Membership::ROLE_BARBER) {
            $membership->additionalRoles()->create(['role' => Membership::ROLE_BARBER]);
        }
        $barber = Barber::factory()->for($barbershop)->for($user, 'user')->create(['active' => true]);

        return [$user, $barber];
    }

    /** @return array{Service, Customer} */
    private function serviceAndCustomer(Barbershop $barbershop, Barber $barber): array
    {
        $service = Service::factory()->for($barbershop)->create(['active' => true, 'duration_minutes' => 30]);
        $barber->services()->syncWithoutDetaching([$service->id]);
        $customer = Customer::factory()->for($barbershop)->create();

        return [$service, $customer];
    }

    private function businessHoursAndAvailability(Barbershop $barbershop, Barber $barber): void
    {
        BusinessHour::factory()->for($barbershop)->create([
            'weekday' => BusinessHour::WEEKDAY_MONDAY,
            'opens_at' => '09:00',
            'closes_at' => '18:00',
            'closed' => false,
        ]);
        BarberAvailability::factory()->for($barber)->create([
            'weekday' => BusinessHour::WEEKDAY_MONDAY,
            'starts_at' => '09:00',
            'ends_at' => '18:00',
            'active' => true,
        ]);
    }

    private function appointment(
        Barbershop $barbershop,
        Barber $barber,
        Service $service,
        Customer $customer,
        string $startsAt = '2026-10-05 11:00:00',
    ): Appointment {
        return Appointment::factory()->for($barbershop)->for($barber)->for($service)->for($customer)->create([
            'starts_at' => $startsAt,
            'ends_at' => date('Y-m-d H:i:s', strtotime($startsAt.' +30 minutes')),
            'status' => Appointment::STATUS_SCHEDULED,
        ]);
    }
}
