<?php

namespace Tests\Feature;

use App\Models\Barber;
use App\Models\Barbershop;
use App\Models\Membership;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BarberServicePricingTest extends TestCase
{
    use RefreshDatabase;

    public function test_price_editing_is_disabled_by_default_and_managers_can_enable_it(): void
    {
        $barbershop = Barbershop::factory()->create();
        $owner = User::factory()->create();
        Membership::factory()->for($owner)->for($barbershop)->create(['role' => Membership::ROLE_OWNER]);

        $this->assertFalse($barbershop->fresh()->barbers_can_edit_service_prices);

        $this->actingAs($owner)
            ->get(route('tenant.settings.edit', $barbershop, false))
            ->assertOk()
            ->assertSee('Precios personales de servicios')
            ->assertSee('name="barbers_can_edit_service_prices"', false);

        $this->actingAs($owner)
            ->put(route('tenant.settings.update', $barbershop, false), ['barbers_can_edit_service_prices' => '1'])
            ->assertRedirect(route('tenant.settings.edit', $barbershop, false));

        $this->assertTrue($barbershop->fresh()->barbers_can_edit_service_prices);

        $this->actingAs($owner)
            ->put(route('tenant.settings.update', $barbershop, false), [])
            ->assertRedirect();
        $this->assertFalse($barbershop->fresh()->barbers_can_edit_service_prices);
    }

    public function test_only_shop_managers_and_platform_admin_can_manage_tenant_settings(): void
    {
        $barbershop = Barbershop::factory()->create();
        $barberUser = User::factory()->create();
        Membership::factory()->for($barberUser)->for($barbershop)->create(['role' => Membership::ROLE_BARBER]);
        $barber = Barber::factory()->for($barbershop)->for($barberUser, 'user')->create();
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $otherOwner = User::factory()->create();
        Membership::factory()->for($owner)->for($barbershop)->create(['role' => Membership::ROLE_OWNER]);
        Membership::factory()->for($admin)->for($barbershop)->create(['role' => Membership::ROLE_ADMIN]);
        $otherShop = Barbershop::factory()->create();
        Membership::factory()->for($otherOwner)->for($otherShop)->create(['role' => Membership::ROLE_OWNER]);
        $settingsUrl = route('tenant.settings.edit', $barbershop, false);

        foreach ([$owner, $admin, User::factory()->create(['is_platform_admin' => true])] as $manager) {
            $this->actingAs($manager)->get($settingsUrl)->assertOk();
            $this->actingAs($manager)
                ->put(route('tenant.settings.update', $barbershop, false), ['barbers_can_edit_service_prices' => '1'])
                ->assertRedirect($settingsUrl);
        }

        $this->actingAs($barber->user)->get($settingsUrl)->assertForbidden();
        $this->actingAs($otherOwner)->get($settingsUrl)->assertForbidden();

        $this->actingAs($owner)
            ->get(route('tenant.dashboard', $barbershop, false))
            ->assertSee(route('tenant.settings.edit', $barbershop));
        $this->actingAs($barber->user)
            ->get(route('tenant.dashboard', $barbershop, false))
            ->assertDontSee(route('tenant.settings.edit', $barbershop));
    }

    public function test_barber_can_set_zero_update_and_clear_prices_only_for_assigned_services(): void
    {
        [$barbershop, $barber, $service, $otherService] = $this->shopWithAssignedServices(true);
        $url = route('tenant.barber-services.self.update', $barbershop, false);

        $this->actingAs($barber->user)
            ->from(route('tenant.barber-services.self.edit', $barbershop, false))
            ->put($url, ['service_ids' => [$service->id], 'service_prices' => [$service->id => '0']])
            ->assertRedirect(route('tenant.barber-services.self.edit', $barbershop, false))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('barber_service', ['barber_id' => $barber->id, 'service_id' => $service->id, 'price_override' => '0.00']);

        $this->actingAs($barber->user)
            ->put($url, ['service_ids' => [$service->id], 'service_prices' => [$service->id => '45.25']])
            ->assertRedirect();
        $this->assertDatabaseHas('barber_service', ['barber_id' => $barber->id, 'service_id' => $service->id, 'price_override' => '45.25']);

        $this->actingAs($barber->user)
            ->put($url, ['service_ids' => [$service->id], 'service_prices' => [$service->id => '']])
            ->assertRedirect();
        $this->assertDatabaseHas('barber_service', ['barber_id' => $barber->id, 'service_id' => $service->id, 'price_override' => null]);

        $this->actingAs($barber->user)
            ->from(route('tenant.barber-services.self.edit', $barbershop, false))
            ->put($url, ['service_ids' => [$service->id], 'service_prices' => [$otherService->id => '20.00']])
            ->assertRedirect(route('tenant.barber-services.self.edit', $barbershop, false))
            ->assertSessionHasErrors('service_prices.'.$otherService->id);

        $otherShop = Barbershop::factory()->create();
        $foreignService = Service::factory()->for($otherShop)->create();
        foreach ([$otherService->id, $foreignService->id] as $invalidServiceId) {
            $this->actingAs($barber->user)
                ->from(route('tenant.barber-services.self.edit', $barbershop, false))
                ->put($url, ['service_ids' => [$service->id], 'service_prices' => [$invalidServiceId => '20.00']])
                ->assertRedirect(route('tenant.barber-services.self.edit', $barbershop, false))
                ->assertSessionHasErrors('service_prices.'.$invalidServiceId);
        }

        $this->assertDatabaseHas('barber_service', ['barber_id' => $barber->id, 'service_id' => $service->id, 'price_override' => null]);
    }

    public function test_malformed_price_maps_are_rejected_without_mutating_pricing_or_assignments(): void
    {
        [$barbershop, $barber, $service] = $this->shopWithAssignedServices(true);
        $barber->services()->updateExistingPivot($service->id, ['price_override' => '17.50']);
        $url = route('tenant.barber-services.self.update', $barbershop, false);

        foreach (['not-an-array', null] as $malformedPrices) {
            $this->actingAs($barber->user)
                ->putJson($url, [
                    'service_ids' => [$service->id],
                    'service_prices' => $malformedPrices,
                ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('service_prices');

            $this->assertDatabaseHas('barber_service', [
                'barber_id' => $barber->id,
                'service_id' => $service->id,
                'price_override' => '17.50',
            ]);
            $this->assertSame('30.00', $service->fresh()->price);
            $this->assertSame([$service->id], $barber->fresh()->services()->pluck('services.id')->all());
            $this->assertTrue($barbershop->fresh()->barbers_can_edit_service_prices);
        }

        $barbershop->update(['barbers_can_edit_service_prices' => false]);
        $this->actingAs($barber->user)
            ->putJson($url, [
                'service_ids' => [],
                'service_prices' => 'not-an-array',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('service_prices');

        $this->assertDatabaseHas('barber_service', [
            'barber_id' => $barber->id,
            'service_id' => $service->id,
            'price_override' => '17.50',
        ]);
        $this->assertSame('30.00', $service->fresh()->price);
        $this->assertSame([$service->id], $barber->fresh()->services()->pluck('services.id')->all());
        $this->assertFalse($barbershop->fresh()->barbers_can_edit_service_prices);
    }

    public function test_disabled_forged_price_edit_is_rejected_without_changing_assignments_or_overrides(): void
    {
        [$barbershop, $barber, $service, $otherService] = $this->shopWithAssignedServices(false);
        $barber->services()->updateExistingPivot($service->id, ['price_override' => '17.50']);

        $this->actingAs($barber->user)
            ->put(route('tenant.barber-services.self.update', $barbershop, false), [
                'service_ids' => [$otherService->id],
                'service_prices' => [$service->id => '99.00'],
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('barber_service', ['barber_id' => $barber->id, 'service_id' => $service->id, 'price_override' => '17.50']);
        $this->assertDatabaseMissing('barber_service', ['barber_id' => $barber->id, 'service_id' => $otherService->id]);
        $this->assertDatabaseCount('barber_service', 1);
    }

    public function test_assignment_sync_by_barber_and_manager_preserves_retained_price_overrides(): void
    {
        [$barbershop, $barber, $service, $otherService] = $this->shopWithAssignedServices(true);
        $barber->services()->updateExistingPivot($service->id, ['price_override' => '23.40']);

        $this->actingAs($barber->user)
            ->put(route('tenant.barber-services.self.update', $barbershop, false), ['service_ids' => [$service->id]])
            ->assertRedirect();
        $this->assertDatabaseHas('barber_service', ['barber_id' => $barber->id, 'service_id' => $service->id, 'price_override' => '23.40']);

        $owner = User::factory()->create();
        Membership::factory()->for($owner)->for($barbershop)->create(['role' => Membership::ROLE_OWNER]);
        $this->actingAs($owner)
            ->put(route('tenant.barber-services.update', [$barbershop, $barber], false), ['service_ids' => [$service->id, $otherService->id]])
            ->assertRedirect();

        $this->assertDatabaseHas('barber_service', ['barber_id' => $barber->id, 'service_id' => $service->id, 'price_override' => '23.40']);
    }

    public function test_storage_limit_price_is_accepted_for_an_assigned_service(): void
    {
        [$barbershop, $barber, $service] = $this->shopWithAssignedServices(true);

        $this->actingAs($barber->user)
            ->put(route('tenant.barber-services.self.update', $barbershop, false), [
                'service_ids' => [$service->id],
                'service_prices' => [$service->id => '999999.99'],
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('barber_service', ['barber_id' => $barber->id, 'service_id' => $service->id, 'price_override' => '999999.99']);
    }

    public function test_invalid_price_values_are_rejected_without_mutating_the_override(): void
    {
        [$barbershop, $barber, $service] = $this->shopWithAssignedServices(true);
        $barber->services()->updateExistingPivot($service->id, ['price_override' => '17.50']);

        foreach (['-0.01', '1000000.00', '1.234', 'not-a-price'] as $price) {
            $this->actingAs($barber->user)
                ->from(route('tenant.barber-services.self.edit', $barbershop, false))
                ->put(route('tenant.barber-services.self.update', $barbershop, false), ['service_ids' => [$service->id], 'service_prices' => [$service->id => $price]])
                ->assertRedirect(route('tenant.barber-services.self.edit', $barbershop, false))
                ->assertSessionHasErrors('service_prices.'.$service->id);

            $this->assertDatabaseHas('barber_service', ['barber_id' => $barber->id, 'service_id' => $service->id, 'price_override' => '17.50']);
        }
    }

    public function test_barbers_see_price_controls_only_when_the_tenant_allows_them(): void
    {
        [$barbershop, $barber, $service] = $this->shopWithAssignedServices(true);

        $this->actingAs($barber->user)
            ->get(route('tenant.barber-services.self.edit', $barbershop, false))
            ->assertOk()
            ->assertSee('Precio base:')
            ->assertSee('Precio personal');

        $owner = User::factory()->create();
        Membership::factory()->for($owner)->for($barbershop)->create(['role' => Membership::ROLE_OWNER]);
        $this->actingAs($owner)
            ->get(route('tenant.barber-services.edit', [$barbershop, $barber], false))
            ->assertOk()
            ->assertDontSee('name="service_prices['.$service->id.']"', false);

        $barbershop->update(['barbers_can_edit_service_prices' => false]);
        $this->actingAs($barber->user)
            ->get(route('tenant.barber-services.self.edit', $barbershop, false))
            ->assertOk()
            ->assertDontSee('name="service_prices['.$service->id.']"', false);
    }

    public function test_inactive_professional_profile_cannot_view_or_update_personal_services(): void
    {
        [$barbershop, $barber, $service] = $this->shopWithAssignedServices(true);
        $barber->update(['active' => false]);
        $barber->services()->updateExistingPivot($service->id, ['price_override' => '17.50']);

        $this->actingAs($barber->user)
            ->get(route('tenant.barber-services.self.edit', $barbershop, false))
            ->assertNotFound();

        $this->actingAs($barber->user)
            ->put(route('tenant.barber-services.self.update', $barbershop, false), [
                'service_ids' => [],
                'service_prices' => [$service->id => '99.00'],
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('barber_service', [
            'barber_id' => $barber->id,
            'service_id' => $service->id,
            'price_override' => '17.50',
        ]);
    }

    /** @return array{Barbershop, Barber, Service, Service} */
    private function shopWithAssignedServices(bool $enabled): array
    {
        $barbershop = Barbershop::factory()->create(['barbers_can_edit_service_prices' => $enabled]);
        $service = Service::factory()->for($barbershop)->create(['price' => '30.00']);
        $otherService = Service::factory()->for($barbershop)->create(['price' => '40.00']);
        $barberUser = User::factory()->create();
        Membership::factory()->for($barberUser)->for($barbershop)->create(['role' => Membership::ROLE_BARBER]);
        $barber = Barber::factory()->for($barbershop)->for($barberUser, 'user')->create();
        $barber->services()->sync([$service->id]);

        return [$barbershop, $barber, $service, $otherService];
    }
}
