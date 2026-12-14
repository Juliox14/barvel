<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Barbershop;
use App\Models\Membership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TenantMembershipManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_and_admin_can_view_members(): void
    {
        $barbershop = Barbershop::factory()->create(['name' => 'Barbería Centro']);
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $barber = User::factory()->create(['name' => 'Carlos Barbero']);
        Membership::factory()->for($owner)->for($barbershop)->create(['role' => Membership::ROLE_OWNER]);
        Membership::factory()->for($admin)->for($barbershop)->create(['role' => Membership::ROLE_ADMIN]);
        Membership::factory()->for($barber)->for($barbershop)->create(['role' => Membership::ROLE_BARBER]);

        $this->actingAs($owner)
            ->get(route('tenant.members.index', $barbershop, false))
            ->assertOk()
            ->assertSee('Equipo y accesos')
            ->assertSee('Carlos Barbero')
            ->assertSee('Invitar miembro')
            ->assertSee('action="'.route('tenant.barbers.invitations.store', $barbershop).'"', false)
            ->assertDontSee('Guardar miembro')
            ->assertDontSee('action="'.route('tenant.members.store', $barbershop).'"', false);

        $this->actingAs($admin)
            ->get(route('tenant.members.index', $barbershop, false))
            ->assertOk()
            ->assertSee('Equipo y accesos')
            ->assertSee('Carlos Barbero')
            ->assertDontSee('name="additional_role"', false);
    }

    public function test_owner_can_add_barber_role_to_their_own_active_membership_from_team(): void
    {
        $barbershop = Barbershop::factory()->create();
        $owner = User::factory()->create();
        $otherOwner = User::factory()->create();
        $membership = Membership::factory()->for($owner)->for($barbershop)->create(['role' => Membership::ROLE_OWNER]);
        $otherMembership = Membership::factory()->for($otherOwner)->for($barbershop)->create(['role' => Membership::ROLE_OWNER]);
        $team = route('tenant.members.index', $barbershop, false);
        $control = 'id="additional-role-'.$membership->id.'" name="additional_role"';

        $this->actingAs($owner)->get($team)
            ->assertOk()
            ->assertSee('Rol adicional')
            ->assertSee($control, false)
            ->assertDontSee('id="additional-role-'.$otherMembership->id.'"', false);

        $this->from($team)->put(route('tenant.members.update', [$barbershop, $membership], false), [
            'role' => Membership::ROLE_OWNER,
            'status' => Membership::STATUS_ACTIVE,
            'additional_role' => Membership::ROLE_BARBER,
        ])->assertRedirect($team)->assertSessionHasNoErrors();

        $this->assertDatabaseHas('memberships', [
            'id' => $membership->id,
            'role' => Membership::ROLE_OWNER,
            'status' => Membership::STATUS_ACTIVE,
        ]);
        $this->assertDatabaseHas('membership_roles', ['membership_id' => $membership->id, 'role' => Membership::ROLE_BARBER]);
        $this->assertDatabaseMissing('membership_roles', ['membership_id' => $otherMembership->id]);

        $this->get($team)->assertOk()
            ->assertSee($control, false)
            ->assertSee('<option value="barber" selected', false);
        $dashboard = route('tenant.dashboard', $barbershop, false);
        $this->get($dashboard)->assertOk()->assertSee('Cambiar a Barbero');

        $this->from($team)->put(route('tenant.members.update', [$barbershop, $membership], false), [
            'role' => Membership::ROLE_OWNER,
            'status' => Membership::STATUS_ACTIVE,
            'additional_role' => '',
        ])->assertRedirect($team)->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('membership_roles', ['membership_id' => $membership->id]);
        $this->assertDatabaseHas('memberships', ['id' => $membership->id, 'role' => Membership::ROLE_OWNER, 'status' => Membership::STATUS_ACTIVE]);
        $this->get($dashboard)->assertOk()->assertDontSee('Cambiar a Barbero');
    }

    public function test_owner_cannot_clear_additional_barber_role_while_the_barber_has_a_pending_appointment(): void
    {
        $this->travelTo('2026-10-05 12:00:00');
        $barbershop = Barbershop::factory()->create(['timezone' => 'America/Mexico_City']);
        $owner = User::factory()->create();
        $membership = Membership::factory()->for($owner)->for($barbershop)->create(['role' => Membership::ROLE_OWNER]);
        $membership->additionalRoles()->create(['role' => Membership::ROLE_BARBER]);
        $barber = Barber::factory()->for($barbershop)->for($owner)->create(['active' => true]);
        $appointment = Appointment::factory()->for($barbershop)->for($barber)->create([
            'starts_at' => '2026-10-05 15:00:00',
            'ends_at' => '2026-10-05 15:30:00',
            'status' => Appointment::STATUS_SCHEDULED,
        ]);
        $team = route('tenant.members.index', $barbershop, false);

        $this->actingAs($owner)->from($team)->put(route('tenant.members.update', [$barbershop, $membership], false), [
            'role' => Membership::ROLE_OWNER,
            'status' => Membership::STATUS_ACTIVE,
            'additional_role' => '',
        ])->assertRedirect($team)->assertSessionHasErrors('appointments');

        $this->assertDatabaseHas('membership_roles', ['membership_id' => $membership->id, 'role' => Membership::ROLE_BARBER]);
        $this->assertDatabaseHas('barbers', ['id' => $barber->id, 'active' => true]);
        $this->assertDatabaseHas('appointments', ['id' => $appointment->id, 'status' => Appointment::STATUS_SCHEDULED]);
    }

    public function test_owner_can_grant_and_remove_additional_administration_without_changing_barber_role(): void
    {
        $barbershop = Barbershop::factory()->create();
        $owner = User::factory()->create();
        $barber = User::factory()->create();
        Membership::factory()->for($owner)->for($barbershop)->create(['role' => Membership::ROLE_OWNER]);
        $membership = Membership::factory()->for($barber)->for($barbershop)->create(['role' => Membership::ROLE_BARBER]);
        $team = route('tenant.members.index', $barbershop, false);
        $update = route('tenant.members.update', [$barbershop, $membership], false);
        $unchanged = ['role' => Membership::ROLE_BARBER, 'status' => Membership::STATUS_ACTIVE];

        $this->actingAs($owner)->get($team)->assertOk()
            ->assertSee('id="additional-role-'.$membership->id.'" name="additional_role"', false)
            ->assertSee('Sin rol adicional');

        $this->from($team)->put($update, $unchanged + ['additional_role' => Membership::ROLE_ADMIN])
            ->assertRedirect($team)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('membership_roles', ['membership_id' => $membership->id, 'role' => Membership::ROLE_ADMIN]);

        $this->from($team)->put($update, $unchanged + ['additional_role' => ''])
            ->assertRedirect($team)->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('membership_roles', ['membership_id' => $membership->id]);
        $this->assertDatabaseHas('memberships', ['id' => $membership->id] + $unchanged);
    }

    public function test_other_admin_cannot_use_the_slide_form_to_grant_additional_administration(): void
    {
        $barbershop = Barbershop::factory()->create();
        $admin = User::factory()->create();
        $barber = User::factory()->create();
        Membership::factory()->for($admin)->for($barbershop)->create(['role' => Membership::ROLE_ADMIN]);
        $membership = Membership::factory()->for($barber)->for($barbershop)->create(['role' => Membership::ROLE_BARBER]);
        $unchanged = ['role' => Membership::ROLE_BARBER, 'status' => Membership::STATUS_ACTIVE];

        $this->actingAs($admin)->put(route('tenant.members.update', [$barbershop, $membership], false), $unchanged + [
            'additional_role' => Membership::ROLE_ADMIN,
        ])->assertForbidden();
        $this->assertDatabaseMissing('membership_roles', ['membership_id' => $membership->id]);
        $this->assertDatabaseHas('memberships', ['id' => $membership->id] + $unchanged);
    }

    public function test_member_page_uses_slide_over_for_invitations_and_membership_edits(): void
    {
        $barbershop = Barbershop::factory()->create();
        $owner = User::factory()->create();
        $member = User::factory()->create(['name' => 'Carlos López', 'email' => 'carlos@example.com']);
        $membership = Membership::factory()->for($member)->for($barbershop)->create([
            'role' => Membership::ROLE_BARBER,
            'status' => Membership::STATUS_ACTIVE,
        ]);
        Membership::factory()->for($owner)->for($barbershop)->create(['role' => Membership::ROLE_OWNER]);

        $this->actingAs($owner)
            ->get(route('tenant.members.index', $barbershop, false))
            ->assertOk()
            ->assertSee('Invitar miembro')
            ->assertSee('Miembros del equipo')
            ->assertSee('Carlos López')
            ->assertSee('role="dialog"', false)
            ->assertSee('aria-modal="true"', false)
            ->assertSee('showPanel($event)', false)
            ->assertSee('hidePanel()', false)
            ->assertDontSee('[tabindex="-1"]', false)
            ->assertSee('action="'.route('tenant.barbers.invitations.store', $barbershop).'"', false)
            ->assertSee('action="'.route('tenant.members.update', [$barbershop, $membership]).'"', false)
            ->assertSee('action="'.route('tenant.members.destroy', [$barbershop, $membership]).'"', false)
            ->assertSee('name="account_name"', false)
            ->assertSee('name="account_email"', false)
            ->assertSee('name="agenda_name"', false)
            ->assertSee('name="role"', false)
            ->assertSee('name="status"', false)
            ->assertSee('name="_method" value="PUT"', false)
            ->assertSee('name="form_context" value="member-'.$membership->id.'"', false);
    }

    public function test_invitation_slide_over_reopens_with_values_after_validation_errors(): void
    {
        $barbershop = Barbershop::factory()->create();
        $owner = User::factory()->create(['email' => 'owner@example.com']);
        Membership::factory()->for($owner)->for($barbershop)->create(['role' => Membership::ROLE_OWNER]);
        $payload = [
            'form_context' => 'invite-member',
            'account_name' => 'Otra persona',
            'account_email' => $owner->email,
            'agenda_name' => 'Otra persona',
        ];

        $this->followingRedirects()
            ->actingAs($owner)
            ->from(route('tenant.members.index', $barbershop, false))
            ->post(route('tenant.barbers.invitations.store', $barbershop, false), $payload)
            ->assertOk()
            ->assertSee('isOpen: true', false)
            ->assertSee('name="form_context" value="invite-member"', false)
            ->assertSee('value="owner@example.com"', false)
            ->assertSee('Este correo ya tiene una cuenta y no se puede invitar como una cuenta nueva.')
            ->assertSee('aria-invalid="true"', false);

        $this->assertDatabaseMissing('users', ['name' => 'Otra persona']);
    }

    public function test_edit_slide_over_reopens_when_last_active_owner_cannot_be_changed(): void
    {
        $barbershop = Barbershop::factory()->create();
        $owner = User::factory()->create();
        $membership = Membership::factory()->for($owner)->for($barbershop)->create([
            'role' => Membership::ROLE_OWNER,
            'status' => Membership::STATUS_ACTIVE,
        ]);
        $payload = [
            'form_context' => 'member-'.$membership->id,
            'role' => Membership::ROLE_ADMIN,
            'status' => Membership::STATUS_ACTIVE,
        ];

        $this->followingRedirects()
            ->actingAs($owner)
            ->from(route('tenant.members.index', $barbershop, false))
            ->put(route('tenant.members.update', [$barbershop, $membership], false), $payload)
            ->assertOk()
            ->assertSee('isOpen: true', false)
            ->assertSee('name="form_context" value="member-'.$membership->id.'"', false)
            ->assertSee('Debe existir al menos un propietario activo en la barbería.');

        $this->assertDatabaseHas('memberships', [
            'id' => $membership->id,
            'role' => Membership::ROLE_OWNER,
            'status' => Membership::STATUS_ACTIVE,
        ]);
    }

    public function test_barber_cannot_manage_members(): void
    {
        $barbershop = Barbershop::factory()->create();
        $barber = User::factory()->create();
        $newMember = User::factory()->create(['email' => 'nuevo@example.com']);
        Membership::factory()->for($barber)->for($barbershop)->create(['role' => Membership::ROLE_BARBER]);

        $this->actingAs($barber)
            ->get(route('tenant.members.index', $barbershop, false))
            ->assertForbidden();

        $this->actingAs($barber)
            ->post(route('tenant.members.store', $barbershop, false), [
                'email' => $newMember->email,
                'role' => Membership::ROLE_BARBER,
                'status' => Membership::STATUS_ACTIVE,
            ])->assertForbidden();

        $this->assertDatabaseMissing('memberships', [
            'user_id' => $newMember->id,
            'barbershop_id' => $barbershop->id,
        ]);
    }

    public function test_user_from_another_barbershop_cannot_access_member_management(): void
    {
        $user = User::factory()->create();
        $allowedBarbershop = Barbershop::factory()->create();
        $blockedBarbershop = Barbershop::factory()->create();
        Membership::factory()->for($user)->for($allowedBarbershop)->create(['role' => Membership::ROLE_OWNER]);

        $this->actingAs($user)
            ->get(route('tenant.members.index', $blockedBarbershop, false))
            ->assertForbidden();
    }

    public function test_admin_cannot_create_or_modify_owner_memberships(): void
    {
        $barbershop = Barbershop::factory()->create();
        $admin = User::factory()->create();
        $owner = User::factory()->create();
        $newMember = User::factory()->create(['email' => 'nuevo@example.com']);
        $ownerMembership = Membership::factory()->for($owner)->for($barbershop)->create(['role' => Membership::ROLE_OWNER]);
        Membership::factory()->for($admin)->for($barbershop)->create(['role' => Membership::ROLE_ADMIN]);

        $this->actingAs($admin)
            ->post(route('tenant.members.store', $barbershop, false), [
                'email' => $newMember->email,
                'role' => Membership::ROLE_OWNER,
            ])
            ->assertForbidden();

        $this->actingAs($admin)
            ->put(route('tenant.members.update', [$barbershop, $ownerMembership], false), [
                'role' => Membership::ROLE_BARBER,
                'status' => Membership::STATUS_INACTIVE,
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('memberships', [
            'user_id' => $newMember->id,
            'barbershop_id' => $barbershop->id,
        ]);
        $this->assertDatabaseHas('memberships', [
            'id' => $ownerMembership->id,
            'role' => Membership::ROLE_OWNER,
            'status' => Membership::STATUS_ACTIVE,
        ]);
    }

    public function test_owner_and_admin_can_add_existing_user_by_email(): void
    {
        $barbershop = Barbershop::factory()->create();
        $owner = User::factory()->create();
        $existingUser = User::factory()->create(['email' => 'barbera@example.com']);
        Membership::factory()->for($owner)->for($barbershop)->create(['role' => Membership::ROLE_OWNER]);

        $response = $this->actingAs($owner)
            ->post(route('tenant.members.store', $barbershop, false), [
                'email' => $existingUser->email,
                'role' => Membership::ROLE_ADMIN,
            ]);

        $response->assertRedirect(route('tenant.members.index', $barbershop, false));

        $this->assertDatabaseHas('memberships', [
            'user_id' => $existingUser->id,
            'barbershop_id' => $barbershop->id,
            'role' => Membership::ROLE_ADMIN,
            'status' => Membership::STATUS_ACTIVE,
        ]);
    }

    public function test_adding_duplicate_updates_existing_membership_instead_of_creating_duplicate(): void
    {
        $barbershop = Barbershop::factory()->create();
        $owner = User::factory()->create();
        $member = User::factory()->create(['email' => 'duplicado@example.com']);
        Membership::factory()->for($owner)->for($barbershop)->create(['role' => Membership::ROLE_OWNER]);
        Membership::factory()->for($member)->for($barbershop)->create([
            'role' => Membership::ROLE_BARBER,
            'status' => Membership::STATUS_ACTIVE,
        ]);

        $this->actingAs($owner)
            ->post(route('tenant.members.store', $barbershop, false), [
                'email' => $member->email,
                'role' => Membership::ROLE_ADMIN,
                'status' => Membership::STATUS_INACTIVE,
            ])
            ->assertRedirect(route('tenant.members.index', $barbershop, false));

        $this->assertDatabaseCount('memberships', 2);
        $this->assertDatabaseHas('memberships', [
            'user_id' => $member->id,
            'barbershop_id' => $barbershop->id,
            'role' => Membership::ROLE_ADMIN,
            'status' => Membership::STATUS_INACTIVE,
        ]);
    }

    public function test_admin_can_update_barber_membership_status_without_granting_administration(): void
    {
        $barbershop = Barbershop::factory()->create();
        $admin = User::factory()->create();
        $member = User::factory()->create();
        $membership = Membership::factory()->for($member)->for($barbershop)->create([
            'role' => Membership::ROLE_BARBER,
            'status' => Membership::STATUS_ACTIVE,
        ]);
        Membership::factory()->for($admin)->for($barbershop)->create(['role' => Membership::ROLE_ADMIN]);

        $this->actingAs($admin)
            ->put(route('tenant.members.update', [$barbershop, $membership], false), [
                'role' => Membership::ROLE_BARBER,
                'status' => Membership::STATUS_INACTIVE,
            ])
            ->assertRedirect(route('tenant.members.index', $barbershop, false));

        $this->assertDatabaseHas('memberships', [
            'id' => $membership->id,
            'role' => Membership::ROLE_BARBER,
            'status' => Membership::STATUS_INACTIVE,
        ]);
    }

    public function test_cannot_demote_deactivate_or_delete_the_last_active_owner(): void
    {
        $barbershop = Barbershop::factory()->create();
        $owner = User::factory()->create();
        $ownerMembership = Membership::factory()->for($owner)->for($barbershop)->create([
            'role' => Membership::ROLE_OWNER,
            'status' => Membership::STATUS_ACTIVE,
        ]);

        $this->actingAs($owner)
            ->from(route('tenant.members.index', $barbershop, false))
            ->put(route('tenant.members.update', [$barbershop, $ownerMembership], false), [
                'role' => Membership::ROLE_ADMIN,
                'status' => Membership::STATUS_ACTIVE,
            ])
            ->assertRedirect(route('tenant.members.index', $barbershop, false))
            ->assertSessionHasErrors('owner');

        $this->assertDatabaseHas('memberships', [
            'id' => $ownerMembership->id,
            'role' => Membership::ROLE_OWNER,
            'status' => Membership::STATUS_ACTIVE,
        ]);

        $this->actingAs($owner)
            ->from(route('tenant.members.index', $barbershop, false))
            ->put(route('tenant.members.update', [$barbershop, $ownerMembership], false), [
                'role' => Membership::ROLE_OWNER,
                'status' => Membership::STATUS_INACTIVE,
            ])
            ->assertRedirect(route('tenant.members.index', $barbershop, false))
            ->assertSessionHasErrors('owner');

        $this->actingAs($owner)
            ->from(route('tenant.members.index', $barbershop, false))
            ->delete(route('tenant.members.destroy', [$barbershop, $ownerMembership], false))
            ->assertRedirect(route('tenant.members.index', $barbershop, false))
            ->assertSessionHasErrors('owner');

        $this->assertDatabaseHas('memberships', [
            'id' => $ownerMembership->id,
            'role' => Membership::ROLE_OWNER,
            'status' => Membership::STATUS_ACTIVE,
        ]);
    }

    public function test_membership_route_cannot_mutate_membership_from_another_barbershop(): void
    {
        $barbershop = Barbershop::factory()->create();
        $otherBarbershop = Barbershop::factory()->create();
        $owner = User::factory()->create();
        $otherMember = User::factory()->create();
        Membership::factory()->for($owner)->for($barbershop)->create(['role' => Membership::ROLE_OWNER]);
        $otherMembership = Membership::factory()->for($otherMember)->for($otherBarbershop)->create([
            'role' => Membership::ROLE_BARBER,
            'status' => Membership::STATUS_ACTIVE,
        ]);

        $this->actingAs($owner)
            ->put(route('tenant.members.update', [$barbershop, $otherMembership], false), [
                'role' => Membership::ROLE_ADMIN,
                'status' => Membership::STATUS_INACTIVE,
            ])
            ->assertNotFound();

        $this->assertDatabaseHas('memberships', [
            'id' => $otherMembership->id,
            'role' => Membership::ROLE_BARBER,
            'status' => Membership::STATUS_ACTIVE,
        ]);
    }

    public function test_platform_admin_can_access_and_manage_members_for_support(): void
    {
        $platformAdmin = User::factory()->create(['is_platform_admin' => true]);
        $barbershop = Barbershop::factory()->create(['name' => 'Barbería Soporte']);
        $existingUser = User::factory()->create(['email' => 'soporte-miembro@example.com']);

        $this->actingAs($platformAdmin)
            ->get(route('tenant.members.index', $barbershop, false))
            ->assertOk()
            ->assertSee('Equipo y accesos');

        $this->actingAs($platformAdmin)
            ->post(route('tenant.members.store', $barbershop, false), [
                'email' => $existingUser->email,
                'role' => Membership::ROLE_BARBER,
                'status' => Membership::STATUS_ACTIVE,
            ])
            ->assertRedirect(route('tenant.members.index', $barbershop, false));

        $this->assertDatabaseHas('memberships', [
            'user_id' => $existingUser->id,
            'barbershop_id' => $barbershop->id,
            'role' => Membership::ROLE_BARBER,
            'status' => Membership::STATUS_ACTIVE,
        ]);
    }
}
