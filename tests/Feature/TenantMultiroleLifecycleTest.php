<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Barbershop;
use App\Models\Membership;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TenantMultiroleLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_revoked_manager_cannot_mutate_barber_membership_after_management_check(): void
    {
        foreach (['store', 'update', 'destroy'] as $operation) {
            $barbershop = Barbershop::factory()->create();
            $admin = User::factory()->create();
            $member = User::factory()->create();
            $adminMembership = Membership::factory()->for($admin)->for($barbershop)->create([
                'role' => Membership::ROLE_ADMIN,
                'status' => Membership::STATUS_ACTIVE,
            ]);
            $membership = Membership::factory()->for($member)->for($barbershop)->create([
                'role' => Membership::ROLE_BARBER,
                'status' => Membership::STATUS_ACTIVE,
            ]);
            $barber = Barber::factory()->for($barbershop)->for($member, 'user')->create(['active' => true]);
            $revokedAfterInitialCheck = false;

            DB::listen(function (QueryExecuted $query) use ($adminMembership, $barbershop, &$revokedAfterInitialCheck): void {
                if ($revokedAfterInitialCheck
                    || ! str_contains($query->sql, 'membership_roles')
                    || ! str_contains($query->sql, 'barbershop_id')
                    || ! in_array($adminMembership->user_id, $query->bindings, true)
                    || ! in_array($barbershop->id, $query->bindings, true)) {
                    return;
                }

                DB::table('memberships')->where('id', $adminMembership->id)->update([
                    'status' => Membership::STATUS_INACTIVE,
                ]);
                $revokedAfterInitialCheck = true;
            });

            $response = match ($operation) {
                'store' => $this->actingAs($admin)->post(route('tenant.members.store', $barbershop, false), [
                    'email' => $member->email,
                    'role' => Membership::ROLE_BARBER,
                    'status' => Membership::STATUS_ACTIVE,
                ]),
                'update' => $this->actingAs($admin)->put(route('tenant.members.update', [$barbershop, $membership], false), [
                    'role' => Membership::ROLE_BARBER,
                    'status' => Membership::STATUS_ACTIVE,
                ]),
                'destroy' => $this->actingAs($admin)->delete(route('tenant.members.destroy', [$barbershop, $membership], false)),
            };

            $response->assertForbidden();
            $this->assertTrue($revokedAfterInitialCheck, 'The manager was revoked after the initial management query.');
            $this->assertDatabaseHas('memberships', [
                'id' => $membership->id,
                'role' => Membership::ROLE_BARBER,
                'status' => Membership::STATUS_ACTIVE,
            ]);
            $this->assertDatabaseMissing('membership_roles', ['membership_id' => $membership->id]);
            $this->assertDatabaseHas('memberships', [
                'id' => $adminMembership->id,
                'status' => Membership::STATUS_INACTIVE,
            ]);
            $this->assertDatabaseHas('barbers', ['id' => $barber->id, 'active' => true]);
            $this->assertDatabaseCount('security_audit_logs', 0);
        }
    }

    public function test_ordinary_membership_form_cannot_grant_ownership(): void
    {
        $barbershop = Barbershop::factory()->create();
        $owner = User::factory()->create();
        $member = User::factory()->create();
        Membership::factory()->for($owner)->for($barbershop)->create(['role' => Membership::ROLE_OWNER]);
        $membership = Membership::factory()->for($member)->for($barbershop)->create(['role' => Membership::ROLE_BARBER]);

        $this->actingAs($owner)
            ->put(route('tenant.members.update', [$barbershop, $membership], false), [
                'role' => Membership::ROLE_OWNER,
                'status' => Membership::STATUS_ACTIVE,
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('memberships', ['id' => $membership->id, 'role' => Membership::ROLE_BARBER]);
    }

    public function test_forged_and_unknown_additional_roles_are_rejected_before_writes(): void
    {
        $barbershop = Barbershop::factory()->create();
        $owner = User::factory()->create();
        $member = User::factory()->create();
        Membership::factory()->for($owner)->for($barbershop)->create(['role' => Membership::ROLE_OWNER]);
        $membership = Membership::factory()->for($member)->for($barbershop)->create(['role' => Membership::ROLE_BARBER]);

        foreach ([Membership::ROLE_OWNER, 'superuser'] as $additionalRole) {
            $this->actingAs($owner)
                ->from(route('tenant.members.index', $barbershop, false))
                ->put(route('tenant.members.update', [$barbershop, $membership], false), [
                    'role' => Membership::ROLE_BARBER,
                    'additional_roles' => [$additionalRole],
                    'status' => Membership::STATUS_ACTIVE,
                ])
                ->assertRedirect(route('tenant.members.index', $barbershop, false))
                ->assertSessionHasErrors('additional_roles.0');
        }

        $this->assertDatabaseMissing('membership_roles', ['membership_id' => $membership->id]);
        $this->assertDatabaseHas('memberships', ['id' => $membership->id, 'role' => Membership::ROLE_BARBER]);
    }

    public function test_owner_can_grant_and_revoke_administration_while_admin_cannot_grant_it(): void
    {
        $barbershop = Barbershop::factory()->create();
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $platformAdmin = User::factory()->create(['is_platform_admin' => true]);
        $member = User::factory()->create();
        Membership::factory()->for($owner)->for($barbershop)->create(['role' => Membership::ROLE_OWNER]);
        Membership::factory()->for($admin)->for($barbershop)->create(['role' => Membership::ROLE_ADMIN]);
        $membership = Membership::factory()->for($member)->for($barbershop)->create(['role' => Membership::ROLE_BARBER]);

        $this->actingAs($platformAdmin)
            ->put(route('tenant.members.update', [$barbershop, $membership], false), [
                'role' => Membership::ROLE_ADMIN,
                'status' => Membership::STATUS_ACTIVE,
            ])
            ->assertForbidden();

        $this->actingAs($admin)
            ->put(route('tenant.members.update', [$barbershop, $membership], false), [
                'role' => Membership::ROLE_ADMIN,
                'status' => Membership::STATUS_ACTIVE,
            ])
            ->assertForbidden();

        $this->actingAs($owner)
            ->put(route('tenant.members.update', [$barbershop, $membership], false), [
                'role' => Membership::ROLE_BARBER,
                'additional_roles' => [Membership::ROLE_ADMIN],
                'status' => Membership::STATUS_ACTIVE,
            ])
            ->assertRedirect(route('tenant.members.index', $barbershop, false));

        $this->assertDatabaseHas('membership_roles', ['membership_id' => $membership->id, 'role' => Membership::ROLE_ADMIN]);

        $this->actingAs($owner)
            ->put(route('tenant.members.update', [$barbershop, $membership], false), [
                'role' => Membership::ROLE_BARBER,
                'additional_roles' => [],
                'status' => Membership::STATUS_ACTIVE,
            ])
            ->assertRedirect(route('tenant.members.index', $barbershop, false));

        $this->assertDatabaseMissing('membership_roles', ['membership_id' => $membership->id, 'role' => Membership::ROLE_ADMIN]);
    }

    public function test_only_owner_can_deactivate_or_delete_an_administrator_membership(): void
    {
        $barbershop = Barbershop::factory()->create();
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $otherAdmin = User::factory()->create();
        Membership::factory()->for($owner)->for($barbershop)->create(['role' => Membership::ROLE_OWNER]);
        Membership::factory()->for($admin)->for($barbershop)->create(['role' => Membership::ROLE_ADMIN]);
        $adminMembership = Membership::factory()->for($otherAdmin)->for($barbershop)->create(['role' => Membership::ROLE_ADMIN]);

        $this->actingAs($admin)
            ->put(route('tenant.members.update', [$barbershop, $adminMembership], false), [
                'role' => Membership::ROLE_ADMIN,
                'status' => Membership::STATUS_INACTIVE,
            ])
            ->assertForbidden();

        $this->actingAs($owner)
            ->put(route('tenant.members.update', [$barbershop, $adminMembership], false), [
                'role' => Membership::ROLE_ADMIN,
                'status' => Membership::STATUS_INACTIVE,
            ])
            ->assertRedirect(route('tenant.members.index', $barbershop, false));

        $this->assertDatabaseHas('memberships', ['id' => $adminMembership->id, 'status' => Membership::STATUS_INACTIVE]);

        $this->actingAs($owner)
            ->delete(route('tenant.members.destroy', [$barbershop, $adminMembership], false))
            ->assertRedirect(route('tenant.members.index', $barbershop, false));

        $this->assertDatabaseMissing('memberships', ['id' => $adminMembership->id]);
    }

    public function test_primary_role_change_preserves_barber_access_and_does_not_block_assigned_appointments(): void
    {
        $this->travelTo('2026-10-05 08:00:00');
        $barbershop = Barbershop::factory()->create(['timezone' => 'America/Mexico_City']);
        $owner = User::factory()->create();
        $member = User::factory()->create();
        Membership::factory()->for($owner)->for($barbershop)->create(['role' => Membership::ROLE_OWNER]);
        $membership = Membership::factory()->for($member)->for($barbershop)->create(['role' => Membership::ROLE_BARBER]);
        $membership->additionalRoles()->create(['role' => Membership::ROLE_ADMIN]);
        $barber = Barber::factory()->for($barbershop)->for($member, 'user')->create(['active' => true]);
        Appointment::factory()->for($barbershop)->for($barber)->create([
            'starts_at' => '2026-10-05 15:00:00',
            'ends_at' => '2026-10-05 15:30:00',
        ]);

        $this->actingAs($owner)
            ->put(route('tenant.members.update', [$barbershop, $membership], false), [
                'role' => Membership::ROLE_ADMIN,
                'additional_roles' => [Membership::ROLE_BARBER],
                'status' => Membership::STATUS_ACTIVE,
            ])
            ->assertRedirect(route('tenant.members.index', $barbershop, false));

        $this->assertDatabaseHas('memberships', ['id' => $membership->id, 'role' => Membership::ROLE_ADMIN]);
        $this->assertDatabaseHas('membership_roles', ['membership_id' => $membership->id, 'role' => Membership::ROLE_BARBER]);
        $this->assertDatabaseHas('barbers', ['id' => $barber->id, 'active' => true]);
    }

    public function test_granting_barber_role_creates_a_profile_with_the_existing_member_identity(): void
    {
        $barbershop = Barbershop::factory()->create();
        $owner = User::factory()->create();
        $member = User::factory()->create(['name' => 'Barbero adicional']);
        Membership::factory()->for($owner)->for($barbershop)->create(['role' => Membership::ROLE_OWNER]);
        $membership = Membership::factory()->for($member)->for($barbershop)->create(['role' => Membership::ROLE_ADMIN]);

        $this->actingAs($owner)
            ->put(route('tenant.members.update', [$barbershop, $membership], false), [
                'role' => Membership::ROLE_ADMIN,
                'additional_roles' => [Membership::ROLE_BARBER],
                'status' => Membership::STATUS_ACTIVE,
            ])
            ->assertRedirect(route('tenant.members.index', $barbershop, false));

        $this->assertDatabaseHas('barbers', [
            'barbershop_id' => $barbershop->id,
            'user_id' => $member->id,
            'display_name' => 'Barbero adicional',
            'active' => true,
        ]);
    }

    public function test_granting_barber_role_reuses_existing_inactive_profile_without_reactivation(): void
    {
        $barbershop = Barbershop::factory()->create();
        $owner = User::factory()->create();
        $member = User::factory()->create();
        Membership::factory()->for($owner)->for($barbershop)->create(['role' => Membership::ROLE_OWNER]);
        $membership = Membership::factory()->for($member)->for($barbershop)->create(['role' => Membership::ROLE_ADMIN]);
        $barber = Barber::factory()->for($barbershop)->for($member, 'user')->create(['active' => false]);

        $this->actingAs($owner)
            ->put(route('tenant.members.update', [$barbershop, $membership], false), [
                'role' => Membership::ROLE_ADMIN,
                'additional_roles' => [Membership::ROLE_BARBER],
                'status' => Membership::STATUS_ACTIVE,
            ])
            ->assertRedirect(route('tenant.members.index', $barbershop, false));

        $this->assertDatabaseCount('barbers', 1);
        $this->assertDatabaseHas('barbers', ['id' => $barber->id, 'active' => false]);
        $this->assertDatabaseHas('membership_roles', ['membership_id' => $membership->id, 'role' => Membership::ROLE_BARBER]);
    }

    public function test_member_form_can_clear_additional_roles_and_hides_forbidden_owner_controls(): void
    {
        $barbershop = Barbershop::factory()->create();
        $owner = Membership::factory()->for($barbershop)->create(['role' => Membership::ROLE_OWNER]);
        $admin = Membership::factory()->for($barbershop)->create(['role' => Membership::ROLE_ADMIN]);
        $admin->additionalRoles()->create(['role' => Membership::ROLE_BARBER]);
        $index = route('tenant.members.index', $barbershop);
        $response = $this->actingAs($admin->user)->get($index)->assertOk();
        $this->assertFalse(str_contains($response->getContent(), 'action="'.route('tenant.members.update', [$barbershop, $owner]).'"'));

        $this->actingAs($owner->user)
            ->from($index)
            ->put(route('tenant.members.update', [$barbershop, $admin]), [
                'role' => Membership::ROLE_ADMIN,
                'status' => Membership::STATUS_ACTIVE,
                'additional_roles_submitted' => '1',
            ])
            ->assertRedirect($index)
            ->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('membership_roles', ['membership_id' => $admin->id, 'role' => Membership::ROLE_BARBER]);
    }

    public function test_omitted_additional_roles_are_preserved_and_barber_profile_is_synchronized(): void
    {
        $barbershop = Barbershop::factory()->create();
        $owner = User::factory()->create();
        $member = User::factory()->create(['name' => 'Perfil persistente']);
        Membership::factory()->for($owner)->for($barbershop)->create(['role' => Membership::ROLE_OWNER]);
        $membership = Membership::factory()->for($member)->for($barbershop)->create(['role' => Membership::ROLE_BARBER]);
        $membership->additionalRoles()->create(['role' => Membership::ROLE_ADMIN]);

        $this->actingAs($owner)
            ->put(route('tenant.members.update', [$barbershop, $membership], false), [
                'role' => Membership::ROLE_BARBER,
                'status' => Membership::STATUS_ACTIVE,
            ])
            ->assertRedirect(route('tenant.members.index', $barbershop, false));

        $this->assertDatabaseHas('membership_roles', ['membership_id' => $membership->id, 'role' => Membership::ROLE_ADMIN]);
        $this->assertDatabaseHas('barbers', [
            'barbershop_id' => $barbershop->id,
            'user_id' => $member->id,
            'display_name' => 'Perfil persistente',
            'active' => true,
        ]);
    }

    public function test_past_and_non_scheduled_appointments_do_not_block_role_withdrawal(): void
    {
        $this->travelTo('2026-10-05 16:15:00');
        $barbershop = Barbershop::factory()->create(['timezone' => 'America/Mexico_City']);
        $owner = User::factory()->create();
        $member = User::factory()->create();
        Membership::factory()->for($owner)->for($barbershop)->create(['role' => Membership::ROLE_OWNER]);
        $membership = Membership::factory()->for($member)->for($barbershop)->create(['role' => Membership::ROLE_BARBER]);
        $membership->additionalRoles()->create(['role' => Membership::ROLE_ADMIN]);
        $barber = Barber::factory()->for($barbershop)->for($member, 'user')->create();
        foreach ([
            [Appointment::STATUS_SCHEDULED, '2026-10-05 10:00:00', '2026-10-05 10:10:00'],
            [Appointment::STATUS_CANCELLED, '2026-10-05 11:00:00', '2026-10-05 11:30:00'],
            [Appointment::STATUS_COMPLETED, '2026-10-05 11:00:00', '2026-10-05 11:30:00'],
            [Appointment::STATUS_NO_SHOW, '2026-10-05 11:00:00', '2026-10-05 11:30:00'],
        ] as [$status, $startsAt, $endsAt]) {
            Appointment::factory()->for($barbershop)->for($barber)->create([
                'status' => $status,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
            ]);
        }

        $this->actingAs($owner)
            ->from(route('tenant.members.index', $barbershop, false))
            ->put(route('tenant.members.update', [$barbershop, $membership], false), [
                'role' => Membership::ROLE_ADMIN,
                'additional_roles' => [],
                'status' => Membership::STATUS_ACTIVE,
            ])
            ->assertRedirect(route('tenant.members.index', $barbershop, false));

        $this->assertDatabaseHas('memberships', ['id' => $membership->id, 'role' => Membership::ROLE_ADMIN]);
        $this->assertDatabaseHas('barbers', ['id' => $barber->id, 'active' => false]);
    }

    public function test_membership_deactivation_and_deletion_are_blocked_by_future_appointments(): void
    {
        $this->travelTo('2026-10-05 16:15:00');
        $barbershop = Barbershop::factory()->create(['timezone' => 'America/Mexico_City']);
        $owner = User::factory()->create();
        $member = User::factory()->create();
        Membership::factory()->for($owner)->for($barbershop)->create(['role' => Membership::ROLE_OWNER]);
        $membership = Membership::factory()->for($member)->for($barbershop)->create(['role' => Membership::ROLE_BARBER]);
        $barber = Barber::factory()->for($barbershop)->for($member, 'user')->create();
        $appointment = Appointment::factory()->for($barbershop)->for($barber)->create([
            'starts_at' => '2026-10-06 10:00:00',
            'ends_at' => '2026-10-06 10:30:00',
        ]);

        $this->actingAs($owner)
            ->from(route('tenant.members.index', $barbershop, false))
            ->put(route('tenant.members.update', [$barbershop, $membership], false), [
                'role' => Membership::ROLE_BARBER,
                'status' => Membership::STATUS_INACTIVE,
                'form_context' => 'member-'.$membership->id,
            ])
            ->assertRedirect(route('tenant.members.index', $barbershop, false))
            ->assertSessionHasErrors('appointments');
        $agenda = route('tenant.appointments.index', [
            'barbershop' => $barbershop,
            'barber_id' => $barber->id,
            'date' => '2026-10-06',
            'appointment' => $appointment->id,
        ]);
        $this->assertStringContainsString($agenda, session('errors')->first('appointments'));
        $page = $this->followingRedirects()
            ->from(route('tenant.members.index', $barbershop, false))
            ->put(route('tenant.members.update', [$barbershop, $membership], false), [
                'role' => Membership::ROLE_BARBER,
                'status' => Membership::STATUS_INACTIVE,
                'form_context' => 'member-'.$membership->id,
            ])->assertOk();
        $this->assertTrue(str_contains($page->getContent(), 'Revisar citas pendientes'), 'The blocking error must provide a link.');
        $this->assertTrue(str_contains($page->getContent(), 'href="'.e($agenda).'"'), 'The link must open the blocked appointment.');

        $this->actingAs($owner)
            ->from(route('tenant.members.index', $barbershop, false))
            ->delete(route('tenant.members.destroy', [$barbershop, $membership], false))
            ->assertRedirect(route('tenant.members.index', $barbershop, false))
            ->assertSessionHasErrors('appointments');

        $this->assertDatabaseHas('memberships', ['id' => $membership->id, 'status' => Membership::STATUS_ACTIVE]);
        $this->assertDatabaseHas('barbers', ['id' => $barber->id, 'active' => true]);
        $this->assertDatabaseHas('appointments', ['id' => $appointment->id, 'status' => Appointment::STATUS_SCHEDULED]);
    }

    public function test_admin_cannot_change_owner_profile_active_state(): void
    {
        $barbershop = Barbershop::factory()->create();
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        Membership::factory()->for($owner)->for($barbershop)->create(['role' => Membership::ROLE_OWNER]);
        Membership::factory()->for($admin)->for($barbershop)->create(['role' => Membership::ROLE_ADMIN]);
        $barber = Barber::factory()->for($barbershop)->for($owner, 'user')->create(['active' => true]);

        $this->actingAs($admin)
            ->put(route('tenant.barbers.update', [$barbershop, $barber], false), [
                'display_name' => $barber->display_name,
                'active' => false,
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('barbers', ['id' => $barber->id, 'active' => true]);
    }

    public function test_profile_deactivation_is_blocked_by_a_future_scheduled_appointment(): void
    {
        $this->travelTo('2026-10-05 12:00:00');
        $barbershop = Barbershop::factory()->create(['timezone' => 'America/Mexico_City']);
        $owner = User::factory()->create();
        $member = User::factory()->create();
        Membership::factory()->for($owner)->for($barbershop)->create(['role' => Membership::ROLE_OWNER]);
        Membership::factory()->for($member)->for($barbershop)->create(['role' => Membership::ROLE_BARBER]);
        $barber = Barber::factory()->for($barbershop)->for($member, 'user')->create(['active' => true]);
        $appointment = Appointment::factory()->for($barbershop)->for($barber)->create([
            'starts_at' => '2026-10-05 15:00:00',
            'ends_at' => '2026-10-05 15:30:00',
        ]);

        $this->actingAs($owner)
            ->from(route('tenant.barbers.index', $barbershop, false))
            ->put(route('tenant.barbers.update', [$barbershop, $barber], false), [
                'display_name' => $barber->display_name,
                'active' => false,
            ])
            ->assertRedirect(route('tenant.barbers.index', $barbershop, false))
            ->assertSessionHasErrors('appointments');

        $this->assertDatabaseHas('barbers', ['id' => $barber->id, 'active' => true]);
        $this->assertDatabaseHas('appointments', ['id' => $appointment->id, 'status' => Appointment::STATUS_SCHEDULED]);
    }

    public function test_removing_barber_role_is_blocked_by_in_progress_scheduled_appointment_without_writes(): void
    {
        $this->travelTo('2026-10-05 16:15:00');
        $barbershop = Barbershop::factory()->create(['timezone' => 'America/Mexico_City']);
        $owner = User::factory()->create();
        $member = User::factory()->create();
        Membership::factory()->for($owner)->for($barbershop)->create(['role' => Membership::ROLE_OWNER]);
        $membership = Membership::factory()->for($member)->for($barbershop)->create(['role' => Membership::ROLE_BARBER]);
        $barber = Barber::factory()->for($barbershop)->for($member, 'user')->create();
        $appointment = Appointment::factory()
            ->for($barbershop)
            ->for($barber)
            ->create(['starts_at' => '2026-10-05 10:00:00', 'ends_at' => '2026-10-05 10:30:00']);

        $this->actingAs($owner)
            ->from(route('tenant.members.index', $barbershop, false))
            ->put(route('tenant.members.update', [$barbershop, $membership], false), [
                'role' => Membership::ROLE_ADMIN,
                'status' => Membership::STATUS_ACTIVE,
            ])
            ->assertRedirect(route('tenant.members.index', $barbershop, false))
            ->assertSessionHasErrors('appointments');

        $this->assertDatabaseHas('memberships', ['id' => $membership->id, 'role' => Membership::ROLE_BARBER]);
        $this->assertDatabaseHas('barbers', ['id' => $barber->id, 'active' => true]);
        $this->assertDatabaseHas('appointments', ['id' => $appointment->id, 'status' => Appointment::STATUS_SCHEDULED]);
    }
}
