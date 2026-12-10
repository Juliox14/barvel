<?php

namespace Tests\Feature;

use App\Models\Barber;
use App\Models\Barbershop;
use App\Models\Membership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardPresentationTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_receives_business_composition_without_claiming_appointment_prices_are_revenue(): void
    {
        $barbershop = Barbershop::factory()->create(['timezone' => 'America/Mexico_City']);
        $owner = User::factory()->create(['name' => 'Lucía Dueña', 'email_verified_at' => now()]);
        Membership::factory()->for($owner)->for($barbershop)->create(['role' => Membership::ROLE_OWNER]);

        $response = $this->actingAs($owner)
            ->get(route('tenant.dashboard', $barbershop, false));

        $response->assertSee('Resumen del negocio')
            ->assertSee('Ocupación')
            ->assertDontSee('America/Mexico_City')
            ->assertDontSee('Ingresos cobrados')
            ->assertDontSee('No hay registros de pago disponibles');

        $sidebar = $this->tenantSidebar($response->getContent());
        $this->assertSame(['Administración', 'Cuenta'], $sidebar['groups']);
        foreach ([
            'Inicio' => route('tenant.dashboard', $barbershop, false),
            'Agenda general' => route('tenant.appointments.index', $barbershop, false),
            'Clientes' => route('tenant.customers.index', $barbershop, false),
            'Equipo' => route('tenant.members.index', $barbershop, false),
            'Disponibilidad del equipo' => route('tenant.barber-availability.index', $barbershop, false),
        ] as $label => $path) {
            $this->assertStringEndsWith($path, $sidebar['links'][$label] ?? '');
        }
        $this->assertArrayHasKey('Servicios', $sidebar['links']);
        $this->assertArrayHasKey('Horarios', $sidebar['links']);
        $this->assertArrayHasKey('Configuración del negocio', $sidebar['links']);
    }

    public function test_barber_receives_personal_composition_without_business_administration_sections(): void
    {
        $barbershop = Barbershop::factory()->create(['timezone' => 'America/Mexico_City']);
        $barberUser = User::factory()->create(['name' => 'Ana Barbera', 'email_verified_at' => now()]);
        Membership::factory()->for($barberUser)->for($barbershop)->create(['role' => Membership::ROLE_BARBER]);
        Barber::factory()->for($barbershop)->for($barberUser, 'user')->create(['display_name' => 'Ana B.']);

        $response = $this->actingAs($barberUser)
            ->get(route('tenant.dashboard', $barbershop, false));

        $response->assertSee('Mi jornada')
            ->assertSee('Ana')
            ->assertDontSee('Resumen del negocio')
            ->assertDontSee('Estado de la barbería')
            ->assertDontSee('Equipo de barbería')
            ->assertDontSee('Ingresos');

        $sidebar = $this->tenantSidebar($response->getContent());
        $this->assertSame(['Mi espacio de barbero', 'Cuenta'], $sidebar['groups']);
        foreach ([
            'Inicio' => route('tenant.dashboard', $barbershop, false),
            'Mis citas' => route('tenant.personal.appointments.index', $barbershop, false),
            'Mis clientes' => route('tenant.personal.customers.index', $barbershop, false),
            'Mis servicios' => route('tenant.barber-services.self.edit', $barbershop, false),
            'Mi perfil profesional' => route('tenant.personal.profile.edit', $barbershop, false),
        ] as $label => $path) {
            $this->assertStringEndsWith($path, $sidebar['links'][$label] ?? '');
        }
        foreach (['Clientes', 'Equipo', 'Disponibilidad del equipo', 'Horarios', 'Servicios', 'Agenda general', 'Configuración del negocio'] as $administrativeLink) {
            $this->assertArrayNotHasKey($administrativeLink, $sidebar['links']);
        }
        $this->assertArrayNotHasKey('Administración', $sidebar['links']);
    }

    public function test_connected_google_calendar_is_presented_as_a_management_state(): void
    {
        $barbershop = Barbershop::factory()->create();
        $barberUser = User::factory()->create(['email_verified_at' => now()]);
        Membership::factory()->for($barberUser)->for($barbershop)->create(['role' => Membership::ROLE_BARBER]);
        $barber = Barber::factory()->for($barbershop)->for($barberUser, 'user')->create();
        $barber->googleCalendarConnection()->create([
            'google_calendar_id' => 'calendar@example.test',
            'connected_at' => now(),
            'sync_status' => 'connected',
        ]);

        $response = $this->actingAs($barberUser)
            ->get(route('tenant.dashboard', $barbershop, false));
        $response->assertOk()
            ->assertSee('Google Calendar conectado')
            ->assertDontSee('Conectar Google Calendar');

        $document = new \DOMDocument;
        @$document->loadHTML('<meta charset="UTF-8">'.$response->getContent());
        $buttons = (new \DOMXPath($document))->query('//nav[@aria-label="Navegación de barbería"]//button[@title="Google Calendar conectado"]');
        $this->assertSame('Google Calendar conectado', trim($buttons->item(0)?->textContent ?? ''));
    }

    /**
     * @return array{groups: array<int, string>, links: array<string, string>}
     */
    private function tenantSidebar(string $html): array
    {
        $document = new \DOMDocument;
        @$document->loadHTML('<meta charset="UTF-8">'.$html);
        $xpath = new \DOMXPath($document);
        $navigation = $xpath->query('//nav[@aria-label="Navegación de barbería"]')->item(0);
        $this->assertNotNull($navigation);

        $groups = [];
        foreach ($xpath->query('.//p', $navigation) as $group) {
            $groups[] = trim($group->textContent);
        }

        $links = [];
        foreach ($xpath->query('.//a', $navigation) as $link) {
            $links[trim($link->textContent)] = $link->getAttribute('href');
        }

        return ['groups' => $groups, 'links' => $links];
    }
}
