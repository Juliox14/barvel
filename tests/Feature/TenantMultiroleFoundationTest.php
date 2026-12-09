<?php

namespace Tests\Feature;

use App\Models\Barber;
use App\Models\Barbershop;
use App\Models\Membership;
use App\Models\MembershipRole;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tests\TestCase;

class TenantMultiroleFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_membership_combines_roles_without_repeating_primary_or_redundant_admin(): void
    {
        $membership = Membership::factory()->create(['role' => Membership::ROLE_OWNER]);
        MembershipRole::query()->create([
            'membership_id' => $membership->id,
            'role' => Membership::ROLE_BARBER,
        ]);

        $this->assertSame([
            Membership::ROLE_OWNER,
            Membership::ROLE_ADMIN,
            Membership::ROLE_BARBER,
        ], $membership->effectiveRoles());
        $this->assertTrue($membership->hasRole(Membership::ROLE_ADMIN));
        $this->assertTrue($membership->canManageTenant());
        $this->assertTrue($membership->canWorkAsBarber());
        $this->assertSame([Membership::ROLE_BARBER], Membership::normalizeAdditionalRoles([
            Membership::ROLE_OWNER,
            Membership::ROLE_ADMIN,
            Membership::ROLE_BARBER,
        ], Membership::ROLE_OWNER));
        $this->assertDatabaseMissing('membership_roles', [
            'membership_id' => $membership->id,
            'role' => Membership::ROLE_ADMIN,
        ]);
    }

    public function test_additional_admin_role_grants_management_without_changing_primary_role(): void
    {
        $membership = Membership::factory()->create(['role' => Membership::ROLE_BARBER]);
        MembershipRole::query()->create([
            'membership_id' => $membership->id,
            'role' => Membership::ROLE_ADMIN,
        ]);

        $this->assertSame(Membership::ROLE_BARBER, $membership->role);
        $this->assertSame([Membership::ROLE_BARBER, Membership::ROLE_ADMIN], $membership->effectiveRoles());
        $this->assertTrue($membership->canManageTenant());
        $this->assertTrue($membership->canWorkAsBarber());
    }

    public function test_invalid_additional_roles_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Membership::normalizeAdditionalRoles(['platform_admin'], Membership::ROLE_BARBER);
    }

    public function test_barber_profiles_do_not_grant_runtime_barber_roles(): void
    {
        $barbershop = Barbershop::factory()->create();
        $user = User::factory()->create();
        $membership = Membership::factory()->for($user)->for($barbershop)->create([
            'role' => Membership::ROLE_ADMIN,
        ]);
        Barber::factory()->for($user)->for($barbershop)->create();

        $this->assertFalse($membership->canWorkAsBarber());
        $this->assertFalse($membership->hasRole(Membership::ROLE_BARBER));
    }

    public function test_additional_roles_are_unique_per_membership(): void
    {
        $membership = Membership::factory()->create(['role' => Membership::ROLE_ADMIN]);
        MembershipRole::query()->create([
            'membership_id' => $membership->id,
            'role' => Membership::ROLE_BARBER,
        ]);

        $this->expectException(QueryException::class);

        MembershipRole::query()->create([
            'membership_id' => $membership->id,
            'role' => Membership::ROLE_BARBER,
        ]);
    }

    public function test_role_scope_matches_effective_roles_only_in_the_requested_tenant(): void
    {
        $barbershop = Barbershop::factory()->create();
        $otherBarbershop = Barbershop::factory()->create();
        $additionalBarber = Membership::factory()->for($barbershop)->create([
            'role' => Membership::ROLE_ADMIN,
            'status' => Membership::STATUS_ACTIVE,
        ]);
        MembershipRole::query()->create([
            'membership_id' => $additionalBarber->id,
            'role' => Membership::ROLE_BARBER,
        ]);
        $otherTenantBarber = Membership::factory()->for($otherBarbershop)->create([
            'role' => Membership::ROLE_ADMIN,
        ]);
        MembershipRole::query()->create([
            'membership_id' => $otherTenantBarber->id,
            'role' => Membership::ROLE_BARBER,
        ]);
        Membership::factory()->for($barbershop)->create([
            'role' => Membership::ROLE_BARBER,
            'status' => Membership::STATUS_INACTIVE,
        ]);

        $memberships = Membership::query()
            ->forTenantRole($barbershop, Membership::ROLE_BARBER)
            ->orderBy('id')
            ->pluck('id');

        $this->assertSame([$additionalBarber->id], $memberships->all());
    }

    public function test_migration_backfills_additional_barber_roles_without_changing_existing_records(): void
    {
        $barbershop = Barbershop::factory()->create();
        $owner = User::factory()->create();
        $ownerMembership = Membership::factory()->for($owner)->for($barbershop)->create([
            'role' => Membership::ROLE_OWNER,
        ]);
        $ownerProfile = Barber::factory()->for($owner)->for($barbershop)->create(['active' => false]);
        $admin = User::factory()->create();
        $adminMembership = Membership::factory()->for($admin)->for($barbershop)->create([
            'role' => Membership::ROLE_ADMIN,
        ]);
        Barber::factory()->for($admin)->for($barbershop)->create(['active' => true]);
        $barber = User::factory()->create();
        $barberMembership = Membership::factory()->for($barber)->for($barbershop)->create([
            'role' => Membership::ROLE_BARBER,
        ]);
        $barberProfile = Barber::factory()->for($barber)->for($barbershop)->create();

        Schema::drop('membership_roles');
        $migration = require database_path('migrations/2026_12_09_062155_create_membership_roles_table.php');
        $migration->up();

        $this->assertDatabaseHas('membership_roles', [
            'membership_id' => $ownerMembership->id,
            'role' => Membership::ROLE_BARBER,
        ]);
        $this->assertDatabaseHas('membership_roles', [
            'membership_id' => $adminMembership->id,
            'role' => Membership::ROLE_BARBER,
        ]);
        $this->assertDatabaseMissing('membership_roles', [
            'membership_id' => $barberMembership->id,
            'role' => Membership::ROLE_BARBER,
        ]);
        $this->assertDatabaseCount('membership_roles', 2);
        $this->assertDatabaseHas('memberships', ['id' => $ownerMembership->id, 'role' => Membership::ROLE_OWNER]);
        $this->assertDatabaseHas('barbers', ['id' => $ownerProfile->id, 'active' => false]);
        $this->assertDatabaseHas('barbers', ['id' => $barberProfile->id, 'active' => true]);
        $this->assertDatabaseCount('barbers', 3);
    }
}
