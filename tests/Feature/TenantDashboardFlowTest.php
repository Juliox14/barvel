<?php

namespace Tests\Feature;

use App\Models\Barber;
use App\Models\Barbershop;
use App\Models\Membership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TenantDashboardFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_platform_admin_dashboard_redirects_to_platform_dashboard(): void
    {
        $platformAdmin = User::factory()->create(['is_platform_admin' => true]);

        $this->actingAs($platformAdmin)
            ->get('/dashboard')
            ->assertRedirect(route('platform.dashboard', absolute: false));
    }

    public function test_one_active_membership_dashboard_redirects_to_tenant_dashboard(): void
    {
        $user = User::factory()->create();
        $barbershop = Barbershop::factory()->create();

        Membership::factory()->for($user)->for($barbershop)->create();

        $this->actingAs($user)
            ->get('/dashboard')
            ->assertRedirect(route('tenant.dashboard', $barbershop, false));
    }

    public function test_multiple_active_memberships_dashboard_redirects_to_selector(): void
    {
        $user = User::factory()->create();

        Membership::factory()->for($user)->for(Barbershop::factory()->create())->create();
        Membership::factory()->for($user)->for(Barbershop::factory()->create())->create();

        $this->actingAs($user)
            ->get('/dashboard')
            ->assertRedirect(route('tenant.selector', absolute: false));
    }

    public function test_inactive_memberships_do_not_count_for_dashboard_destination(): void
    {
        $user = User::factory()->create();
        $inactiveBarbershop = Barbershop::factory()->create();
        $activeBarbershop = Barbershop::factory()->create();

        Membership::factory()->for($user)->for($inactiveBarbershop)->create([
            'status' => Membership::STATUS_INACTIVE,
        ]);
        Membership::factory()->for($user)->for($activeBarbershop)->create();

        $this->actingAs($user)
            ->get('/dashboard')
            ->assertRedirect(route('tenant.dashboard', $activeBarbershop, false));
    }

    public function test_dashboard_redirects_role_only_user_to_safe_customer_access_without_staff_access(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $barbershop = Barbershop::factory()->create();

        $this->actingAs($user)
            ->get('/dashboard')
            ->assertRedirect(route('customer.access.show', absolute: false));

        $this->get(route('tenant.dashboard', $barbershop, false))->assertForbidden();
        $this->assertDatabaseCount('memberships', 0);
    }

    public function test_tenant_dashboard_denies_user_with_no_or_other_barbershop_membership(): void
    {
        $user = User::factory()->create();
        $allowedBarbershop = Barbershop::factory()->create();
        $blockedBarbershop = Barbershop::factory()->create();

        $this->actingAs($user)
            ->get(route('tenant.dashboard', $blockedBarbershop, false))
            ->assertForbidden();

        Membership::factory()->for($user)->for($allowedBarbershop)->create();

        $this->actingAs($user)
            ->get(route('tenant.dashboard', $blockedBarbershop, false))
            ->assertForbidden();
    }

    public function test_platform_admin_can_access_tenant_dashboard(): void
    {
        $platformAdmin = User::factory()->create(['is_platform_admin' => true]);
        $barbershop = Barbershop::factory()->create();

        $this->actingAs($platformAdmin)
            ->get(route('tenant.dashboard', $barbershop, false))
            ->assertOk()
            ->assertSee('Administrador de plataforma');
    }

    public function test_tenant_dashboard_uses_a_role_specific_composition(): void
    {
        $barbershop = Barbershop::factory()->create();

        foreach ([
            Membership::ROLE_OWNER => ['Resumen del negocio', 'Mi jornada'],
            Membership::ROLE_ADMIN => ['Resumen del negocio', 'Mi jornada'],
            Membership::ROLE_BARBER => ['Mi jornada', 'Resumen del negocio'],
        ] as $role => [$heading, $hiddenHeading]) {
            $user = User::factory()->create();
            Membership::factory()->for($user)->for($barbershop)->create(['role' => $role]);

            $this->actingAs($user)
                ->get(route('tenant.dashboard', $barbershop, false))
                ->assertOk()
                ->assertSee($heading)
                ->assertDontSee($hiddenHeading);
        }
    }

    public function test_both_multirole_combinations_receive_the_same_unified_dashboard(): void
    {
        foreach ([Membership::ROLE_OWNER => Membership::ROLE_BARBER, Membership::ROLE_BARBER => Membership::ROLE_ADMIN] as $primary => $additional) {
            $barbershop = Barbershop::factory()->create();
            $user = User::factory()->create();
            $membership = Membership::factory()->for($user)->for($barbershop)->create(['role' => $primary]);
            $membership->additionalRoles()->create(['role' => $additional]);
            Barber::factory()->for($user)->for($barbershop)->create();

            $this->actingAs($user)
                ->get(route('tenant.dashboard', ['barbershop' => $barbershop, 'view' => 'personal']))
                ->assertOk()
                ->assertSee('Citas del negocio')
                ->assertSee('Mi jornada')
                ->assertSee('Mi espacio de barbero')
                ->assertSee(route('tenant.personal.appointments.index', $barbershop), false)
                ->assertDontSee('Cambiar vista del dashboard');
        }
    }

    public function test_login_uses_tenant_aware_redirect_and_ignores_cross_tenant_intended_dashboard(): void
    {
        $user = User::factory()->create();
        $allowedBarbershop = Barbershop::factory()->create();
        $blockedBarbershop = Barbershop::factory()->create();

        Membership::factory()->for($user)->for($allowedBarbershop)->create();

        $this->get(route('tenant.dashboard', $blockedBarbershop, false))
            ->assertRedirect(route('login', absolute: false));

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertRedirect(route('tenant.dashboard', $allowedBarbershop, false));
    }

    public function test_login_rejects_external_intended_dashboard_urls(): void
    {
        $user = User::factory()->create();
        $barbershop = Barbershop::factory()->create();

        Membership::factory()->for($user)->for($barbershop)->create();

        $this->withSession([
            'url.intended' => 'https://evil.example/barbershops/'.$barbershop->slug.'/dashboard',
        ])->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertRedirect(route('tenant.dashboard', $barbershop, false));
    }

    public function test_navigation_shows_tenant_aware_link_for_single_membership_and_platform_admin(): void
    {
        $user = User::factory()->create();
        $barbershop = Barbershop::factory()->create();
        Membership::factory()->for($user)->for($barbershop)->create();

        $tenantResponse = $this->actingAs($user)->get(route('tenant.dashboard', $barbershop, false));

        $tenantResponse->assertOk()
            ->assertSee(route('tenant.dashboard', $barbershop), false)
            ->assertSee('Mi jornada')
            ->assertDontSee('Resumen del negocio');

        $platformAdmin = User::factory()->create(['is_platform_admin' => true]);

        $platformResponse = $this->actingAs($platformAdmin)->get(route('platform.dashboard', absolute: false));

        $platformResponse->assertOk()
            ->assertSee(route('platform.dashboard'), false)
            ->assertSee('Dashboard global');
    }
}
