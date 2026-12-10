<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Barber;
use App\Models\BarberAvailability;
use App\Models\Barbershop;
use App\Models\BusinessHour;
use App\Models\Membership;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class RoleDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_role_dashboards_are_no_longer_the_authenticated_landing_flow(): void
    {
        $user = User::factory()->create(['role' => 'client']);
        $barbershop = Barbershop::factory()->create();

        Membership::factory()->for($user)->for($barbershop)->create();

        $this->actingAs($user)
            ->get('/dashboard')
            ->assertRedirect(route('tenant.dashboard', $barbershop, false));
    }

    public function test_legacy_role_only_user_without_membership_gets_safe_customer_fallback_not_staff_access(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $barbershop = Barbershop::factory()->create();

        $this->actingAs($user)
            ->get('/dashboard')
            ->assertRedirect(route('customer.access.show', absolute: false));

        $this->get(route('tenant.dashboard', $barbershop, false))->assertForbidden();
        $this->assertDatabaseCount('memberships', 0);
    }

    public function test_barber_receives_only_personal_appointments_and_no_business_metrics(): void
    {
        $this->travelTo('2026-10-05 08:00:00 America/Mexico_City');
        $shop = Barbershop::factory()->create(['timezone' => 'America/Mexico_City']);
        $user = User::factory()->create(['name' => 'Rosa Barber']);
        Membership::factory()->for($user)->for($shop)->create(['role' => Membership::ROLE_BARBER]);
        $barber = Barber::factory()->for($shop)->for($user)->create(['active' => true]);
        $otherBarber = Barber::factory()->for($shop)->create(['active' => true]);
        BusinessHour::factory()->for($shop)->create([
            'weekday' => BusinessHour::WEEKDAY_MONDAY, 'opens_at' => '09:00', 'closes_at' => '17:00', 'closed' => false,
        ]);
        BarberAvailability::factory()->for($barber)->create([
            'weekday' => BusinessHour::WEEKDAY_MONDAY, 'starts_at' => '09:00', 'ends_at' => '17:00', 'active' => true,
        ]);
        $service = Service::factory()->for($shop)->create(['duration_minutes' => 30]);
        $ownAppointment = Appointment::factory()->for($shop)->for($barber)->for($service)->create([
            'starts_at' => '2026-10-05 10:00:00',
            'ends_at' => '2026-10-05 10:30:00',
            'price' => '25.00',
        ]);
        Appointment::factory()->for($shop)->for($barber)->for($service)->create([
            'starts_at' => '2026-10-05 12:00:00', 'ends_at' => '2026-10-05 12:30:00', 'price' => null,
        ]);
        Appointment::factory()->for($shop)->for($barber)->for($service)->create([
            'starts_at' => '2026-10-05 13:00:00', 'ends_at' => '2026-10-05 13:30:00', 'price' => '0.00',
        ]);
        Appointment::factory()->for($shop)->for($otherBarber)->for($service)->create([
            'starts_at' => '2026-10-05 11:00:00',
            'ends_at' => '2026-10-05 11:30:00',
            'price' => '40.00',
        ]);

        $this->actingAs($user)->get(route('tenant.dashboard', $shop, false))
            ->assertOk()
            ->assertViewHas('dashboard', function (array $dashboard) use ($ownAppointment): bool {
                return $dashboard['mode'] === 'personal'
                    && $dashboard['can_switch'] === false
                    && $dashboard['date'] === '2026-10-05'
                    && $dashboard['now_label'] === '08:00'
                    && $dashboard['next_label'] === 'Próxima cita'
                    && $dashboard['schedule']['next_gap'] === '09:00–10:00'
                    && $dashboard['permissions']['create'] === true
                    && $dashboard['metrics']['total'] === 3
                    && count($dashboard['appointments']) === 3
                    && $dashboard['appointments'][0]['id'] === $ownAppointment->id
                    && $dashboard['appointments'][0]['price'] === '$25.00'
                    && str_contains($dashboard['appointments'][0]['url'], 'appointment='.$ownAppointment->id)
                    && str_contains($dashboard['appointments'][0]['url'], 'date=2026-10-05')
                    && $dashboard['appointments'][1]['price'] === null
                    && $dashboard['appointments'][2]['price'] === '$0.00'
                    && $dashboard['next']['id'] === $ownAppointment->id
                    && ! array_key_exists('working_barbers', $dashboard['metrics']);
            })
            ->assertViewMissing('activeMembers')
            ->assertViewMissing('inactiveMemberCount');
    }

    public function test_business_dashboard_classifies_elapsed_scheduled_appointments_without_mutating_them(): void
    {
        $this->travelTo('2026-10-05 11:00:00 America/Mexico_City');
        $shop = Barbershop::factory()->create(['timezone' => 'America/Mexico_City']);
        $owner = User::factory()->create();
        Membership::factory()->for($owner)->for($shop)->create(['role' => Membership::ROLE_OWNER]);
        $barber = Barber::factory()->for($shop)->create(['active' => true]);
        $service = Service::factory()->for($shop)->create(['duration_minutes' => 30]);
        $staleAppointment = Appointment::factory()->for($shop)->for($barber)->for($service)->create([
            'starts_at' => '2026-10-05 10:30:00',
            'ends_at' => '2026-10-05 11:00:00',
        ]);

        $this->actingAs($owner)->get(route('tenant.dashboard', $shop, false))
            ->assertOk()
            ->assertViewHas('dashboard', function (array $dashboard) use ($staleAppointment): bool {
                $attention = $dashboard['attention'][0] ?? [];

                return $dashboard['metrics']['total'] === 1
                    && $dashboard['metrics']['completed'] === 0
                    && $dashboard['metrics']['remaining'] === 0
                    && $dashboard['metrics']['progress_total'] === 1
                    && $dashboard['classification'] === [
                        'upcoming' => 0,
                        'current' => 0,
                        'stale' => 1,
                        'completed' => 0,
                        'cancelled' => 0,
                        'no_show' => 0,
                    ]
                    && $attention['kind'] === 'stale'
                    && $attention['count'] === 1
                    && str_contains($attention['url'], 'appointment='.$staleAppointment->id)
                    && str_contains($dashboard['tomorrow_url'], 'date=2026-10-06')
                    && $staleAppointment->fresh()->status === Appointment::STATUS_SCHEDULED
                    && ! str_contains($attention['url'], '/complete');
            });
    }

    public function test_dashboard_classifies_appointment_time_boundaries_and_statuses_exactly_once(): void
    {
        $this->travelTo('2026-10-05 10:00:00 America/Mexico_City');
        $shop = Barbershop::factory()->create(['timezone' => 'America/Mexico_City']);
        $owner = User::factory()->create();
        Membership::factory()->for($owner)->for($shop)->create(['role' => Membership::ROLE_OWNER]);
        $barber = Barber::factory()->for($shop)->create(['active' => true]);
        $service = Service::factory()->for($shop)->create(['duration_minutes' => 30]);

        foreach ([
            [Appointment::STATUS_SCHEDULED, '10:00:00', '10:30:00'],
            [Appointment::STATUS_SCHEDULED, '09:30:00', '10:00:00'],
            [Appointment::STATUS_SCHEDULED, '10:30:00', '11:00:00'],
            [Appointment::STATUS_COMPLETED, '09:00:00', '09:30:00'],
            [Appointment::STATUS_CANCELLED, '11:00:00', '11:30:00'],
            [Appointment::STATUS_NO_SHOW, '11:30:00', '12:00:00'],
        ] as [$status, $startsAt, $endsAt]) {
            Appointment::factory()->for($shop)->for($barber)->for($service)->create([
                'starts_at' => '2026-10-05 '.$startsAt,
                'ends_at' => '2026-10-05 '.$endsAt,
                'status' => $status,
            ]);
        }

        $this->actingAs($owner)->get(route('tenant.dashboard', $shop, false))
            ->assertOk()
            ->assertViewHas('dashboard', fn (array $dashboard): bool => $dashboard['classification'] === [
                'upcoming' => 1,
                'current' => 1,
                'stale' => 1,
                'completed' => 1,
                'cancelled' => 1,
                'no_show' => 1,
            ] && array_sum($dashboard['classification']) === $dashboard['metrics']['total']
                && $dashboard['metrics']['progress_total'] === 4);
    }

    public function test_personal_dashboard_navigation_uses_the_barbers_own_next_workday(): void
    {
        [$shop, $user, $barber] = $this->personalDashboardContext('10:00');
        $barber->availabilities()->update(['active' => false]);
        BusinessHour::factory()->for($shop)->create([
            'weekday' => BusinessHour::WEEKDAY_TUESDAY, 'opens_at' => '09:00', 'closes_at' => '17:00', 'closed' => false,
        ]);
        BarberAvailability::factory()->for($barber)->create([
            'weekday' => BusinessHour::WEEKDAY_TUESDAY, 'starts_at' => '09:00', 'ends_at' => '17:00', 'active' => true,
        ]);

        $this->actingAs($user)->get(route('tenant.dashboard', $shop, false))
            ->assertOk()
            ->assertViewHas('dashboard', fn (array $dashboard): bool => $dashboard['schedule']['next_working_date'] === '2026-10-06'
                && str_contains($dashboard['schedule']['next_working_url'], 'date=2026-10-06')
                && $dashboard['tomorrow_url'] === route('tenant.appointments.index', [
                    'barbershop' => $shop,
                    'date' => '2026-10-06',
                ]));
    }

    #[TestWith([Membership::ROLE_OWNER, 'Propietario'])]
    #[TestWith([Membership::ROLE_ADMIN, 'Administrador'])]
    #[TestWith([Membership::ROLE_BARBER, 'Administrador'])]
    public function test_manager_can_switch_between_business_and_own_personal_dashboard_without_changing_role(string $primaryRole, string $roleLabel): void
    {
        $this->travelTo('2026-10-05 08:00:00 America/Mexico_City');
        $shop = Barbershop::factory()->create(['timezone' => 'America/Mexico_City']);
        $user = User::factory()->create();
        $membership = Membership::factory()->for($user)->for($shop)->create(['role' => $primaryRole]);
        $additionalRole = $primaryRole === Membership::ROLE_BARBER ? Membership::ROLE_ADMIN : Membership::ROLE_BARBER;
        $membership->additionalRoles()->create(['role' => $additionalRole]);
        $barber = Barber::factory()->for($shop)->for($user)->create(['active' => true]);
        $otherBarber = Barber::factory()->for($shop)->create(['active' => true]);
        BusinessHour::factory()->for($shop)->create([
            'weekday' => BusinessHour::WEEKDAY_MONDAY, 'opens_at' => '09:00', 'closes_at' => '17:00', 'closed' => false,
        ]);
        foreach ([$barber, $otherBarber] as $scheduledBarber) {
            BarberAvailability::factory()->for($scheduledBarber)->create([
                'weekday' => BusinessHour::WEEKDAY_MONDAY, 'starts_at' => '09:00', 'ends_at' => '17:00', 'active' => true,
            ]);
        }
        $service = Service::factory()->for($shop)->create(['duration_minutes' => 30]);
        $ownAppointment = Appointment::factory()->for($shop)->for($barber)->for($service)->create([
            'starts_at' => '2026-10-05 10:00:00', 'ends_at' => '2026-10-05 10:30:00',
        ]);
        Appointment::factory()->for($shop)->for($otherBarber)->for($service)->create([
            'starts_at' => '2026-10-05 11:00:00', 'ends_at' => '2026-10-05 11:30:00',
        ]);

        $dashboardUrl = route('tenant.dashboard', $shop);
        $personalUrl = $dashboardUrl.'?view=personal';
        $businessUrl = $dashboardUrl.'?view=business';
        $personalAgenda = route('tenant.personal.appointments.index', $shop);
        $businessAgenda = route('tenant.appointments.index', $shop);
        $customers = route('tenant.customers.index', $shop);
        $availability = route('tenant.personal.availability.index', $shop);

        $this->actingAs($user)->get($dashboardUrl)
            ->assertOk()
            ->assertSee('Cambiar a Barbero')
            ->assertSee('href="'.$personalUrl.'"', false)
            ->assertSee('Resumen del negocio')
            ->assertSee('href="'.$businessAgenda.'"', false)
            ->assertDontSee('Mi jornada')
            ->assertDontSee($personalAgenda);

        $this->get($personalUrl)
            ->assertOk()
            ->assertSee('Cambiar a '.$roleLabel)
            ->assertSee('href="'.$businessUrl.'"', false)
            ->assertSee('href="'.$personalAgenda.'"', false)
            ->assertSee('href="'.$personalAgenda.'?create=appointment"', false)
            ->assertSee('href="'.$availability.'"', false)
            ->assertDontSee($businessAgenda)
            ->assertDontSee($customers)
            ->assertDontSee('Resumen del negocio')
            ->assertViewHas('dashboard', fn (array $dashboard): bool => $dashboard['mode'] === 'personal'
                && $dashboard['can_switch'] === true
                && count($dashboard['appointments']) === 1
                && $dashboard['appointments'][0]['id'] === $ownAppointment->id
                && str_starts_with($dashboard['appointments'][0]['url'], $personalAgenda.'?')
                && str_starts_with($dashboard['tomorrow_url'], $personalAgenda.'?'));

        foreach ([$personalAgenda, $availability, route('tenant.barber-services.self.edit', $shop)] as $ownPage) {
            $this->get($ownPage)
                ->assertOk()
                ->assertSee('href="'.$personalUrl.'"', false)
                ->assertSee('href="'.$personalAgenda.'"', false)
                ->assertDontSee($businessAgenda)
                ->assertDontSee($customers);
        }

        $branding = route('tenant.branding.edit', $shop);
        $business = $this->get($businessUrl)
            ->assertOk()
            ->assertSee('Cambiar a Barbero')
            ->assertViewHas('dashboard', fn (array $dashboard): bool => $dashboard['mode'] === 'business'
                && $dashboard['metrics']['working_barbers'] === 2
                && $dashboard['schedule']['state'] === 'outside_hours');
        if ($primaryRole === Membership::ROLE_OWNER) {
            $business->assertSee('href="'.$branding.'"', false);
        } else {
            $business->assertDontSee('href="'.$branding.'"', false);
        }
        $this->assertSame($primaryRole, $membership->fresh()->role);
        $this->assertSame([$additionalRole], $membership->additionalRoles()->pluck('role')->all());
    }

    public function test_a_profile_without_an_effective_barber_role_does_not_grant_the_personal_dashboard_in_any_tenant(): void
    {
        $shop = Barbershop::factory()->create();
        $otherShop = Barbershop::factory()->create();
        $user = User::factory()->create();
        Membership::factory()->for($user)->for($shop)->create(['role' => Membership::ROLE_OWNER]);
        Barber::factory()->for($shop)->for($user)->create(['active' => true]);

        $membership = Membership::factory()->for($user)->for($otherShop)->create(['role' => Membership::ROLE_ADMIN]);
        $role = $membership->additionalRoles()->create(['role' => Membership::ROLE_BARBER]);
        $barber = Barber::factory()->for($otherShop)->for($user)->create(['active' => true]);
        $personalUrl = route('tenant.dashboard', ['barbershop' => $otherShop, 'view' => 'personal']);

        $this->actingAs($user)->get($personalUrl)->assertOk();
        $this->get(route('tenant.dashboard', $shop))->assertOk()->assertDontSee('Cambiar a Barbero');
        $this->get(route('tenant.dashboard', ['barbershop' => $shop, 'view' => 'personal']))->assertForbidden();

        $barber->update(['active' => false]);
        $this->get($personalUrl)->assertForbidden();
        $barber->update(['active' => true]);
        $role->delete();
        $this->get($personalUrl)->assertForbidden();
    }

    public function test_barber_cannot_request_business_view_or_use_an_unlinked_barber_profile(): void
    {
        $shop = Barbershop::factory()->create();
        $user = User::factory()->create();
        Membership::factory()->for($user)->for($shop)->create(['role' => Membership::ROLE_BARBER]);
        Barber::factory()->for($shop)->create(['active' => true]);

        $this->actingAs($user)
            ->get(route('tenant.dashboard', ['barbershop' => $shop, 'view' => 'business'], false))
            ->assertForbidden();

        $this->actingAs($user)->get(route('tenant.dashboard', $shop, false))
            ->assertOk()
            ->assertDontSee('Cambiar a')
            ->assertViewHas('dashboard', fn (array $dashboard): bool => $dashboard['mode'] === 'personal'
                && $dashboard['permissions']['create'] === false
                && $dashboard['metrics']['total'] === 0
                && $dashboard['appointments'] === []);
    }

    public function test_member_cannot_request_another_tenants_dashboard(): void
    {
        $ownShop = Barbershop::factory()->create();
        $otherShop = Barbershop::factory()->create();
        $user = User::factory()->create();
        Membership::factory()->for($user)->for($ownShop)->create(['role' => Membership::ROLE_BARBER]);

        $this->actingAs($user)
            ->get(route('tenant.dashboard', $otherShop, false))
            ->assertForbidden();
    }

    public function test_dashboard_rejects_unknown_view_values(): void
    {
        $shop = Barbershop::factory()->create();
        $user = User::factory()->create();
        Membership::factory()->for($user)->for($shop)->create(['role' => Membership::ROLE_OWNER]);

        $this->actingAs($user)
            ->get(route('tenant.dashboard', ['barbershop' => $shop, 'view' => 'platform'], false))
            ->assertSessionHasErrors('view');
    }

    public function test_personal_hero_context_describes_the_next_appointment_before_the_day_starts(): void
    {
        [$shop, $user, $barber, $service] = $this->personalDashboardContext('08:00');
        $appointment = Appointment::factory()->for($shop)->for($barber)->for($service)->create([
            'starts_at' => '2026-10-05 10:00:00', 'ends_at' => '2026-10-05 10:30:00',
        ]);

        $this->actingAs($user)->get(route('tenant.dashboard', $shop, false))
            ->assertOk()
            ->assertViewHas('dashboard', fn (array $dashboard): bool => $dashboard['next']['id'] === $appointment->id
                && $dashboard['next_label'] === 'Próxima cita'
                && $dashboard['next_empty_title'] === null
                && $dashboard['next_context'] === 'Comienza en 120 minutos.');
    }

    public function test_personal_hero_describes_a_scheduled_overlap_without_claiming_service_started(): void
    {
        [$shop, $user, $barber, $service] = $this->personalDashboardContext('10:15');
        $appointment = Appointment::factory()->for($shop)->for($barber)->for($service)->create([
            'starts_at' => '2026-10-05 10:00:00', 'ends_at' => '2026-10-05 10:30:00',
        ]);

        $this->actingAs($user)->get(route('tenant.dashboard', $shop, false))
            ->assertOk()
            ->assertViewHas('dashboard', fn (array $dashboard): bool => $dashboard['next']['id'] === $appointment->id
                && $dashboard['next_label'] === 'Cita en horario'
                && $dashboard['next_context'] === 'La cita está dentro de su horario programado.');
    }

    public function test_personal_hero_shows_remaining_availability_after_last_appointment(): void
    {
        [$shop, $user, $barber, $service] = $this->personalDashboardContext('12:00');
        Appointment::factory()->for($shop)->for($barber)->for($service)->create([
            'starts_at' => '2026-10-05 10:00:00', 'ends_at' => '2026-10-05 11:00:00',
            'status' => Appointment::STATUS_COMPLETED,
        ]);

        $this->actingAs($user)->get(route('tenant.dashboard', $shop, false))
            ->assertOk()
            ->assertViewHas('dashboard', fn (array $dashboard): bool => $dashboard['next'] === null
                && $dashboard['next_empty_title'] === 'Disponibilidad restante'
                && $dashboard['next_context'] === 'Siguiente intervalo libre: 12:00–17:00.'
                && $dashboard['schedule']['next_gap'] === '12:00–17:00');
    }

    public function test_personal_hero_shows_free_time_during_a_configured_workday_without_appointments(): void
    {
        [$shop, $user] = $this->personalDashboardContext('10:00');

        $this->actingAs($user)->get(route('tenant.dashboard', $shop, false))
            ->assertOk()
            ->assertViewHas('dashboard', fn (array $dashboard): bool => $dashboard['next'] === null
                && $dashboard['next_empty_title'] === 'Disponibilidad restante'
                && $dashboard['next_context'] === 'Siguiente intervalo libre: 10:00–17:00.');
    }

    public function test_personal_hero_identifies_a_day_off_and_the_next_real_workday(): void
    {
        [$shop, $user, $barber] = $this->personalDashboardContext('10:00');
        $barber->availabilities()->update(['active' => false]);
        BusinessHour::factory()->for($shop)->create([
            'weekday' => BusinessHour::WEEKDAY_TUESDAY, 'opens_at' => '09:00', 'closes_at' => '17:00', 'closed' => false,
        ]);
        BarberAvailability::factory()->for($barber)->create([
            'weekday' => BusinessHour::WEEKDAY_TUESDAY, 'starts_at' => '09:00', 'ends_at' => '17:00', 'active' => true,
        ]);

        $this->actingAs($user)->get(route('tenant.dashboard', $shop, false))
            ->assertOk()
            ->assertViewHas('dashboard', fn (array $dashboard): bool => $dashboard['next'] === null
                && $dashboard['next_empty_title'] === 'Día libre'
                && $dashboard['next_context'] === 'Tu próxima jornada es martes 6 de octubre.'
                && $dashboard['schedule']['next_working_day'] === 'martes 6 de octubre');
    }

    public function test_personal_hero_summarizes_the_day_after_working_hours_end(): void
    {
        [$shop, $user, $barber, $service] = $this->personalDashboardContext('18:00', true, true, '09:00', '17:00');
        foreach ([
            [Appointment::STATUS_COMPLETED, '10:00:00', '10:30:00'],
            [Appointment::STATUS_NO_SHOW, '11:00:00', '11:30:00'],
            [Appointment::STATUS_CANCELLED, '12:00:00', '12:30:00'],
        ] as [$status, $startsAt, $endsAt]) {
            Appointment::factory()->for($shop)->for($barber)->for($service)->create([
                'starts_at' => '2026-10-05 '.$startsAt, 'ends_at' => '2026-10-05 '.$endsAt, 'status' => $status,
            ]);
        }

        $this->actingAs($user)->get(route('tenant.dashboard', $shop, false))
            ->assertOk()
            ->assertViewHas('dashboard', fn (array $dashboard): bool => $dashboard['next'] === null
                && $dashboard['next_empty_title'] === 'Jornada finalizada'
                && $dashboard['next_context'] === 'Hoy completaste 1 cita.');
    }

    public function test_personal_hero_distinguishes_missing_schedule_configuration_from_a_day_off(): void
    {
        [$shop, $user] = $this->personalDashboardContext('10:00', false, false);

        $this->actingAs($user)->get(route('tenant.dashboard', $shop, false))
            ->assertOk()
            ->assertViewHas('dashboard', fn (array $dashboard): bool => $dashboard['next'] === null
                && $dashboard['next_empty_title'] === 'Horario sin configurar'
                && $dashboard['next_context'] === 'No hay un horario de trabajo configurado para hoy.');
    }

    /** @return array{0: Barbershop, 1: User, 2: Barber, 3: Service} */
    private function personalDashboardContext(
        string $currentTime,
        bool $configureBusinessHours = true,
        bool $configureAvailability = true,
        string $opensAt = '09:00',
        string $closesAt = '17:00',
    ): array {
        $this->travelTo('2026-10-05 '.$currentTime.' America/Mexico_City');
        $shop = Barbershop::factory()->create(['timezone' => 'America/Mexico_City']);
        $user = User::factory()->create(['name' => 'Rosa Barber']);
        Membership::factory()->for($user)->for($shop)->create(['role' => Membership::ROLE_BARBER]);
        $barber = Barber::factory()->for($shop)->for($user)->create(['active' => true]);
        $service = Service::factory()->for($shop)->create(['duration_minutes' => 30]);

        if ($configureBusinessHours) {
            BusinessHour::factory()->for($shop)->create([
                'weekday' => BusinessHour::WEEKDAY_MONDAY,
                'opens_at' => $opensAt,
                'closes_at' => $closesAt,
                'closed' => false,
            ]);
        }
        if ($configureAvailability) {
            BarberAvailability::factory()->for($barber)->create([
                'weekday' => BusinessHour::WEEKDAY_MONDAY,
                'starts_at' => $opensAt,
                'ends_at' => $closesAt,
                'active' => true,
            ]);
        }

        return [$shop, $user, $barber, $service];
    }

    public function test_business_occupancy_uses_only_effective_business_and_barber_availability(): void
    {
        $this->travelTo('2026-10-05 08:00:00 America/Mexico_City');
        $shop = Barbershop::factory()->create(['timezone' => 'America/Mexico_City']);
        $owner = User::factory()->create();
        Membership::factory()->for($owner)->for($shop)->create(['role' => Membership::ROLE_OWNER]);
        BusinessHour::factory()->for($shop)->create([
            'weekday' => BusinessHour::WEEKDAY_MONDAY, 'opens_at' => '09:00', 'closes_at' => '17:00', 'closed' => false,
        ]);
        $barber = Barber::factory()->for($shop)->create(['active' => true]);
        $service = Service::factory()->for($shop)->create(['duration_minutes' => 60]);
        $barber->availabilities()->create([
            'weekday' => BusinessHour::WEEKDAY_MONDAY, 'starts_at' => '10:00', 'ends_at' => '14:00', 'active' => true,
        ]);
        Appointment::factory()->for($shop)->for($barber)->for($service)->create([
            'starts_at' => '2026-10-05 10:00:00', 'ends_at' => '2026-10-05 11:00:00',
        ]);
        Appointment::factory()->for($shop)->for($barber)->for($service)->create([
            'starts_at' => '2026-10-05 11:00:00', 'ends_at' => '2026-10-05 12:00:00', 'status' => Appointment::STATUS_COMPLETED,
        ]);
        Appointment::factory()->for($shop)->for($barber)->for($service)->create([
            'starts_at' => '2026-10-05 12:00:00', 'ends_at' => '2026-10-05 14:00:00', 'status' => Appointment::STATUS_CANCELLED,
        ]);
        Appointment::factory()->for($shop)->for($barber)->for($service)->create([
            'starts_at' => '2026-10-05 14:00:00', 'ends_at' => '2026-10-05 16:00:00', 'status' => Appointment::STATUS_NO_SHOW,
        ]);

        $this->actingAs($owner)->get(route('tenant.dashboard', $shop, false))
            ->assertOk()
            ->assertViewHas('dashboard', fn (array $dashboard): bool => $dashboard['metrics']['available_minutes'] === 240
                && $dashboard['metrics']['occupancy'] === 50.0
                && $dashboard['metrics']['remaining'] === 1
                && $dashboard['metrics']['working_barbers'] === 1
                && count($dashboard['appointments']) === 1
                && $dashboard['appointments'][0]['status'] === Appointment::STATUS_SCHEDULED);
    }
}
