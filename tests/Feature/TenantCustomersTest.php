<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Barbershop;
use App\Models\Customer;
use App\Models\CustomerPreference;
use App\Models\Membership;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TenantCustomersTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_and_admin_can_view_only_their_alphabetized_customers(): void
    {
        $barbershop = Barbershop::factory()->create();
        $otherBarbershop = Barbershop::factory()->create();
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        Membership::factory()->for($owner)->for($barbershop)->create(['role' => Membership::ROLE_OWNER]);
        Membership::factory()->for($admin)->for($barbershop)->create(['role' => Membership::ROLE_ADMIN]);
        Customer::factory()->for($barbershop)->create(['name' => 'Zoe Cliente', 'phone' => '555-0002', 'email' => 'zoe@example.com']);
        Customer::factory()->for($barbershop)->create(['name' => 'Ana Cliente', 'phone' => '555-0001', 'email' => 'ana@example.com']);
        Customer::factory()->for($otherBarbershop)->create(['name' => 'Cliente ajeno', 'email' => 'ajeno@example.com']);

        foreach ([$owner, $admin] as $manager) {
            $response = $this->actingAs($manager)->get(route('tenant.customers.index', $barbershop, false));

            $response->assertOk()
                ->assertSee('Ana Cliente')
                ->assertSee('ana@example.com')
                ->assertSee('555-0001')
                ->assertSee('Zoe Cliente')
                ->assertSee(route('tenant.customers.index', $barbershop), false)
                ->assertSee(route('tenant.members.index', $barbershop), false)
                ->assertSee(route('tenant.services.index', $barbershop), false)
                ->assertSee(route('tenant.business-hours.index', $barbershop), false)
                ->assertSee(route('tenant.barber-availability.index', $barbershop), false)
                ->assertDontSee('Cliente ajeno')
                ->assertViewHas('customers', fn ($customers): bool => $customers->pluck('name')->all() === ['Ana Cliente', 'Zoe Cliente']);
        }
    }

    public function test_manager_cannot_access_another_tenants_customer_directory(): void
    {
        $barbershop = Barbershop::factory()->create();
        $otherBarbershop = Barbershop::factory()->create();
        $owner = User::factory()->create();
        Membership::factory()->for($owner)->for($barbershop)->create(['role' => Membership::ROLE_OWNER]);
        Customer::factory()->for($otherBarbershop)->create(['name' => 'Cliente de otra barbería']);

        $this->actingAs($owner)
            ->get(route('tenant.customers.index', $otherBarbershop, false))
            ->assertForbidden();
    }

    public function test_platform_admin_can_view_customers_for_support(): void
    {
        $barbershop = Barbershop::factory()->create();
        $platformAdmin = User::factory()->create(['is_platform_admin' => true]);
        Customer::factory()->for($barbershop)->create(['name' => 'Cliente de soporte']);

        $this->actingAs($platformAdmin)
            ->get(route('tenant.customers.index', $barbershop, false))
            ->assertOk()
            ->assertSee('Cliente de soporte');
    }

    public function test_customer_page_requires_authentication(): void
    {
        $barbershop = Barbershop::factory()->create();

        $this->get(route('tenant.customers.index', $barbershop, false))
            ->assertRedirect(route('login'));
    }

    public function test_inactive_member_customer_account_and_outsider_cannot_view_customers(): void
    {
        $barbershop = Barbershop::factory()->create();
        $inactiveBarber = User::factory()->create();
        $inactiveAdmin = User::factory()->create();
        $customerAccount = User::factory()->create();
        $outsider = User::factory()->create();
        Membership::factory()->for($inactiveBarber)->for($barbershop)->create([
            'role' => Membership::ROLE_BARBER,
            'status' => Membership::STATUS_INACTIVE,
        ]);
        Membership::factory()->for($inactiveAdmin)->for($barbershop)->create([
            'role' => Membership::ROLE_ADMIN,
            'status' => Membership::STATUS_INACTIVE,
        ]);
        Customer::factory()->for($barbershop)->for($customerAccount, 'user')->create();

        foreach ([$inactiveBarber, $inactiveAdmin, $customerAccount, $outsider] as $user) {
            $this->actingAs($user)
                ->get(route('tenant.customers.index', $barbershop, false))
                ->assertForbidden();
        }
    }

    public function test_barber_sees_an_empty_regular_client_table_not_the_customer_directory_or_appointment_history(): void
    {
        $barbershop = Barbershop::factory()->create();
        $barberUser = User::factory()->create();
        Membership::factory()->for($barberUser)->for($barbershop)->create(['role' => Membership::ROLE_BARBER]);
        $barber = Barber::factory()->for($barbershop)->for($barberUser, 'user')->create();
        $customer = Customer::factory()->for($barbershop)->for(User::factory())->create(['name' => 'Cliente con citas', 'email' => 'private@example.com']);
        Appointment::factory()->for($barbershop)->for($barber)->for($customer)->create();
        Customer::factory()->for($barbershop)->create(['name' => 'Cliente sin cuenta']);
        $otherBarbershop = Barbershop::factory()->create();
        Customer::factory()->for($otherBarbershop)->create(['name' => 'Cliente ajeno']);

        $this->actingAs($barberUser)->get(route('tenant.customers.index', $barbershop, false))
            ->assertOk()
            ->assertSee('Mis clientes habituales')
            ->assertSee('Todavía no tienes clientes habituales.')
            ->assertSee('Nombre')
            ->assertSee('Correo electrónico')
            ->assertSee('Teléfono')
            ->assertViewHas('customers', fn ($customers): bool => $customers->isEmpty())
            ->assertViewHas('canManageMembers', false)
            ->assertDontSee('Cliente con citas')
            ->assertDontSee('private@example.com')
            ->assertDontSee('Cliente sin cuenta')
            ->assertDontSee('Cliente ajeno')
            ->assertDontSee('Directorio de clientes')
            ->assertDontSee('Invitar');

        $this->get(route('tenant.customers.index', $otherBarbershop, false))->assertForbidden();
    }

    public function test_barber_sees_only_same_tenant_customers_who_prefer_their_active_barber_profile(): void
    {
        $barbershop = Barbershop::factory()->create();
        $barberUser = User::factory()->create();
        Membership::factory()->for($barberUser)->for($barbershop)->create(['role' => Membership::ROLE_BARBER]);
        $barber = Barber::factory()->for($barbershop)->for($barberUser, 'user')->create();
        $otherBarber = Barber::factory()->for($barbershop)->create();
        $preferredUser = User::factory()->create();
        $preferred = Customer::factory()->for($barbershop)->for($preferredUser, 'user')->create(['name' => 'Preferente', 'email' => 'prefiere@example.com', 'phone' => '555-0101']);
        CustomerPreference::factory()->for($preferred)->create(['preferences' => ['preferred_barber_id' => $barber->id]]);
        $otherPreference = Customer::factory()->for($barbershop)->create(['name' => 'Otro barbero', 'email' => 'otro@example.com']);
        CustomerPreference::factory()->for($otherPreference)->create(['preferences' => ['preferred_barber_id' => $otherBarber->id]]);
        $unpreferred = Customer::factory()->for($barbershop)->create(['name' => 'Sin preferencia']);
        $foreignShop = Barbershop::factory()->create();
        $foreignPreference = Customer::factory()->for($foreignShop)->create(['name' => 'Preferencia ajena']);
        CustomerPreference::factory()->for($foreignPreference)->create(['preferences' => ['preferred_barber_id' => $barber->id]]);
        $appointmentOnly = Customer::factory()->for($barbershop)->create(['name' => 'Solo cita']);
        Appointment::factory()->for($barbershop)->for($barber)->for($appointmentOnly)->create();

        $this->actingAs($preferredUser)->put(route('customer.profile.preferences.update', $barbershop), [
            'preferred_barber_id' => $barber->id,
        ])->assertRedirect(route('customer.profile.show', $barbershop));

        $this->actingAs($barberUser)->get(route('tenant.customers.index', $barbershop, false))
            ->assertOk()
            ->assertSee('Preferente')
            ->assertSee('prefiere@example.com')
            ->assertSee('555-0101')
            ->assertDontSee('Otro barbero')
            ->assertDontSee('Sin preferencia')
            ->assertDontSee('Preferencia ajena')
            ->assertDontSee('Solo cita')
            ->assertViewHas('customers', fn ($customers): bool => $customers->pluck('id')->all() === [$preferred->id])
            ->assertViewHas('canManageMembers', false);

        $this->actingAs($preferredUser)->put(route('customer.profile.preferences.update', $barbershop), [])
            ->assertRedirect(route('customer.profile.show', $barbershop));

        $this->actingAs($barberUser)->get(route('tenant.customers.index', $barbershop, false))
            ->assertOk()
            ->assertDontSee('Preferente')
            ->assertViewHas('customers', fn ($customers): bool => $customers->isEmpty());
    }

    public function test_barber_with_no_active_linked_profile_sees_no_preferred_customers(): void
    {
        $barbershop = Barbershop::factory()->create();
        $barberUser = User::factory()->create();
        Membership::factory()->for($barberUser)->for($barbershop)->create(['role' => Membership::ROLE_BARBER]);
        $inactiveBarber = Barber::factory()->for($barbershop)->for($barberUser, 'user')->create(['active' => false]);
        $customer = Customer::factory()->for($barbershop)->create(['name' => 'Cliente visible solo si está activo']);
        CustomerPreference::factory()->for($customer)->create(['preferences' => ['preferred_barber_id' => $inactiveBarber->id]]);

        $this->actingAs($barberUser)->get(route('tenant.customers.index', $barbershop, false))
            ->assertOk()
            ->assertSee('Todavía no tienes clientes habituales.')
            ->assertDontSee('Cliente visible solo si está activo')
            ->assertViewHas('customers', fn ($customers): bool => $customers->isEmpty());
    }

    public function test_barber_navigation_shows_only_accessible_sections_across_tenant_pages(): void
    {
        $barbershop = Barbershop::factory()->create();
        $barberUser = User::factory()->create();
        Membership::factory()->for($barberUser)->for($barbershop)->create(['role' => Membership::ROLE_BARBER]);
        Barber::factory()->for($barbershop)->for($barberUser, 'user')->create();

        foreach (['tenant.dashboard', 'tenant.appointments.index', 'tenant.customers.index'] as $route) {
            $response = $this->actingAs($barberUser)->get(route($route, $barbershop, false))->assertOk();
            $document = new DOMDocument;
            $document->loadHTML($response->getContent());
            $xpath = new DOMXPath($document);
            $navigation = $xpath->query('//nav[@aria-label="Navegación de barbería"]')->item(0);

            $this->assertNotNull($navigation);
            foreach (['tenant.dashboard', 'tenant.personal.appointments.index', 'tenant.personal.customers.index', 'tenant.personal.availability.index', 'tenant.personal.profile.edit'] as $accessibleRoute) {
                $this->assertSame(1, $xpath->query('.//a[@href="'.route($accessibleRoute, $barbershop).'"]', $navigation)->length);
            }
            foreach (['Equipo', 'Servicios', 'Horarios', 'Disponibilidad', 'Marca', 'Reportes', 'Inventario', 'Configuración', 'Próximamente'] as $label) {
                $this->assertStringNotContainsString($label, $navigation->textContent);
            }
        }
    }

    public function test_customer_page_shows_empty_state_and_paginates_customers(): void
    {
        $barbershop = Barbershop::factory()->create();
        $owner = User::factory()->create();
        Membership::factory()->for($owner)->for($barbershop)->create(['role' => Membership::ROLE_OWNER]);

        $this->actingAs($owner)
            ->get(route('tenant.customers.index', $barbershop, false))
            ->assertOk()
            ->assertSee('Todavía no hay clientes.');

        Customer::factory()->count(16)->for($barbershop)->sequence(
            ['name' => 'Cliente 01'],
            ['name' => 'Cliente 02'],
            ['name' => 'Cliente 03'],
            ['name' => 'Cliente 04'],
            ['name' => 'Cliente 05'],
            ['name' => 'Cliente 06'],
            ['name' => 'Cliente 07'],
            ['name' => 'Cliente 08'],
            ['name' => 'Cliente 09'],
            ['name' => 'Cliente 10'],
            ['name' => 'Cliente 11'],
            ['name' => 'Cliente 12'],
            ['name' => 'Cliente 13'],
            ['name' => 'Cliente 14'],
            ['name' => 'Cliente 15'],
            ['name' => 'Cliente 16'],
        )->create();

        $this->get(route('tenant.customers.index', $barbershop, false))
            ->assertOk()
            ->assertViewHas('customers', fn ($customers): bool => $customers->count() === 15 && $customers->currentPage() === 1)
            ->assertSee('customers_page=2', false);

        $this->get(route('tenant.customers.index', $barbershop, false).'?customers_page=2')
            ->assertOk()
            ->assertViewHas('customers', fn ($customers): bool => $customers->count() === 1 && $customers->currentPage() === 2)
            ->assertSee('Cliente 16');
    }

    public function test_customer_navigation_is_visible_to_managers_and_barbers_and_has_an_icon(): void
    {
        $barbershop = Barbershop::factory()->create();
        $owner = User::factory()->create();
        $barber = User::factory()->create();
        Membership::factory()->for($owner)->for($barbershop)->create(['role' => Membership::ROLE_OWNER]);
        Membership::factory()->for($barber)->for($barbershop)->create(['role' => Membership::ROLE_BARBER]);
        Barber::factory()->for($barber)->for($barbershop)->create();
        $href = route('tenant.customers.index', $barbershop);

        $managerResponse = $this->actingAs($owner)->get(route('tenant.customers.index', $barbershop, false));
        $managerResponse->assertOk();
        $managerDocument = new DOMDocument;
        $managerDocument->loadHTML($managerResponse->getContent());
        $managerXPath = new DOMXPath($managerDocument);
        $customerLinks = $managerXPath->query('//a[@href="'.$href.'"]');

        $this->assertSame(1, $customerLinks->length);
        $customerIcons = $managerXPath->query('.//*[@data-icon="clients" and @aria-hidden="true"]', $customerLinks->item(0));
        $this->assertSame(1, $customerIcons->length);
        $this->assertStringContainsString("mask-image: url('".asset(config('dashboard-icons.icons.clients'))."')", $customerIcons->item(0)->getAttribute('style'));

        $this->actingAs($barber)
            ->get(route('tenant.dashboard', $barbershop, false))
            ->assertOk()
            ->assertSee(route('tenant.personal.customers.index', $barbershop), false)
            ->assertDontSee('href="'.$href.'"', false);
    }

    public function test_manager_with_barber_role_does_not_see_the_team_directory_in_personal_customers(): void
    {
        $barbershop = Barbershop::factory()->create();
        $barber = Barber::factory()->for($barbershop)->create();
        $barbershop->memberships()->where('user_id', $barber->user_id)->firstOrFail()
            ->additionalRoles()->create(['role' => Membership::ROLE_ADMIN]);
        $ownCustomer = Customer::factory()->for($barbershop)->create(['name' => 'Cliente habitual propio']);
        CustomerPreference::factory()->for($ownCustomer)->create(['preferences' => ['preferred_barber_id' => $barber->id]]);
        $otherBarber = Barber::factory()->for($barbershop)->create();
        $otherCustomer = Customer::factory()->for($barbershop)->create(['name' => 'Cliente habitual de otro barbero']);
        CustomerPreference::factory()->for($otherCustomer)->create(['preferences' => ['preferred_barber_id' => $otherBarber->id]]);

        $this->actingAs($barber->user)
            ->get(route('tenant.personal.customers.index', ['barbershop' => $barbershop, 'barber_id' => $otherBarber->id]))
            ->assertOk()
            ->assertSee('Cliente habitual propio')
            ->assertDontSee('Cliente habitual de otro barbero');
        $this->get(route('tenant.customers.index', $barbershop))->assertOk()->assertSee('Cliente habitual de otro barbero');
    }
}
