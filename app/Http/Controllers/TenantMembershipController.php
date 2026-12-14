<?php

namespace App\Http\Controllers;

use App\Models\Barber;
use App\Models\Barbershop;
use App\Models\Membership;
use App\Models\User;
use App\Support\BarberRoleLifecycle;
use App\Support\SecurityAuditLogger;
use App\Support\TableSort;
use App\Support\TenantDashboard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class TenantMembershipController extends Controller
{
    public function index(Request $request, Barbershop $barbershop): View
    {
        $this->authorizeManagement($barbershop);

        /** @var User $user */
        $user = $request->user();

        $sortColumns = [
            'name' => 'users.name',
            'role' => static function ($query, string $direction): void {
                $query->orderByRaw("CASE memberships.role WHEN 'owner' THEN 'Propietario' WHEN 'admin' THEN 'Administrador' WHEN 'barber' THEN 'Barbero' ELSE memberships.role END {$direction}");
            },
            'status' => static function ($query, string $direction): void {
                $query->orderByRaw("CASE memberships.status WHEN 'active' THEN 'Activo' ELSE 'Inactivo' END {$direction}");
            },
        ];
        $sortState = TableSort::state($request, $sortColumns, 'name');
        $membershipsQuery = $barbershop->memberships()->getQuery()
            ->with(['user', 'additionalRoles'])
            ->join('users', 'users.id', '=', 'memberships.user_id')
            ->select('memberships.*');
        if ($sortState['requested']) {
            TableSort::apply($membershipsQuery, $sortColumns, $sortState['sort'], $sortState['direction']);
        } else {
            $membershipsQuery->orderBy('users.name')->orderBy('memberships.id');
        }
        $memberships = $membershipsQuery->get();

        return view('tenant.members-index', [
            'barbershop' => $barbershop,
            'memberships' => $memberships,
            'sortState' => $sortState,
            'roleLabels' => $this->roleLabels(),
            'statusLabels' => $this->statusLabels(),
            'roleLabel' => TenantDashboard::roleLabel(TenantDashboard::membershipFor($user, $barbershop)),
            'canManageMembers' => true,
            'canEditAdditionalRoles' => $this->isActiveOwner($user, $barbershop),
        ]);
    }

    public function store(Request $request, Barbershop $barbershop, SecurityAuditLogger $auditLogger, BarberRoleLifecycle $barberLifecycle): RedirectResponse
    {
        $this->authorizeManagement($barbershop);
        $validated = $request->validate([
            'email' => ['required', 'email', Rule::exists(User::class, 'email')],
            'role' => ['required', Rule::in($this->roles())],
            'additional_roles' => ['sometimes', 'array'],
            'additional_roles.*' => ['string', Rule::in([Membership::ROLE_ADMIN, Membership::ROLE_BARBER])],
            'status' => ['nullable', Rule::in($this->statuses())],
        ], ['email.exists' => 'El correo debe pertenecer a una cuenta existente.']);

        $actor = $request->user();
        [$subject, $membership, $wasExisting, $saved, $oldRoles, $oldStatus] = DB::transaction(function () use ($barbershop, $validated, $actor, $barberLifecycle): array {
            $barbershop->newQuery()->whereKey($barbershop->id)->lockForUpdate()->firstOrFail();
            $this->authorizeManagement($barbershop);
            $subject = User::query()->where('email', $validated['email'])->firstOrFail();
            $membership = Membership::query()->firstOrNew(['user_id' => $subject->id, 'barbershop_id' => $barbershop->id]);
            if ($membership->exists) {
                $membership->refresh();
                $membership->load('additionalRoles');
            }

            $wasExisting = $membership->exists;
            $oldRoles = $membership->exists ? [$membership->role, ...$membership->additionalRoles->pluck('role')->all()] : [];
            $oldStatus = $membership->exists ? $membership->status : '';
            $primaryRole = $validated['role'];
            $additionalRoles = $validated['additional_roles'] ?? ($wasExisting ? $membership->additionalRoles->pluck('role')->all() : []);
            $additionalRoles = Membership::normalizeAdditionalRoles($additionalRoles, $primaryRole);
            $status = $validated['status'] ?? Membership::STATUS_ACTIVE;
            $this->assertLifecycleChangeAllowed($actor, $membership, $primaryRole, $status, $additionalRoles);
            $this->ensureLastActiveOwnerRemains($barbershop, $membership, $primaryRole, $status);
            $losesBarberAccess = $membership->exists && $membership->status === Membership::STATUS_ACTIVE
                && $membership->canWorkAsBarber() && ($status !== Membership::STATUS_ACTIVE || ! $this->hasRole($primaryRole, $additionalRoles, Membership::ROLE_BARBER));
            if ($losesBarberAccess) {
                $barber = Barber::query()->where('barbershop_id', $barbershop->id)->where('user_id', $membership->user_id)->first();
                if ($barber !== null) {
                    $barberLifecycle->ensureCanStopWorking($barbershop, $barber, 'appointments');
                }
            }

            $membership->fill(['role' => $primaryRole, 'status' => $status])->save();
            $this->syncAdditionalRoles($membership, $additionalRoles);
            $membership->setRelation('additionalRoles', $membership->additionalRoles()->get());
            $barberLifecycle->syncProfile($membership, $status === Membership::STATUS_ACTIVE && $membership->canWorkAsBarber());

            return [$subject, $membership, $wasExisting, true, $oldRoles, $oldStatus];
        });

        if ($saved) {
            $auditLogger->record($wasExisting ? 'tenant.membership.updated' : 'tenant.membership.created', $actor, $subject, $barbershop->id, [
                'role' => $membership->role,
                'status' => $membership->status,
                'old_roles' => $this->serializeRoles($oldRoles),
                'new_roles' => $this->serializeRoles([$membership->role, ...$membership->additionalRoles->pluck('role')->all()]),
                'old_status' => $oldStatus,
                'new_status' => $membership->status,
            ], $request);
        }

        return redirect()->route('tenant.members.index', $barbershop)->with('status', 'Membresía guardada correctamente.');
    }

    public function update(Request $request, Barbershop $barbershop, Membership $membership, SecurityAuditLogger $auditLogger, BarberRoleLifecycle $barberLifecycle): RedirectResponse
    {
        abort_unless($membership->barbershop_id === $barbershop->id, 404);
        $this->authorizeManagement($barbershop);
        $validated = $request->validate([
            'role' => ['required', Rule::in($this->roles())],
            'additional_role' => ['sometimes', 'missing_with:additional_roles', 'nullable', 'string', Rule::in([Membership::ROLE_ADMIN, Membership::ROLE_BARBER])],
            'additional_roles' => ['sometimes', 'array'],
            'additional_roles.*' => ['string', Rule::in([Membership::ROLE_ADMIN, Membership::ROLE_BARBER])],
            'status' => ['required', Rule::in($this->statuses())],
        ]);
        $actor = $request->user();
        $subject = User::query()->findOrFail($membership->user_id);

        [$saved, $oldRoles, $oldStatus] = DB::transaction(function () use ($barbershop, $membership, $validated, $actor, $barberLifecycle): array {
            $barbershop->newQuery()->whereKey($barbershop->id)->lockForUpdate()->firstOrFail();
            $this->authorizeManagement($barbershop);
            $membership->refresh();
            $membership->load('additionalRoles');
            $oldRoles = [$membership->role, ...$membership->additionalRoles->pluck('role')->all()];
            $oldStatus = $membership->status;
            $additionalRoles = array_key_exists('additional_role', $validated)
                ? (array) $validated['additional_role']
                : ($validated['additional_roles'] ?? $membership->additionalRoles->pluck('role')->all());
            $additionalRoles = Membership::normalizeAdditionalRoles($additionalRoles, $validated['role']);
            $this->assertLifecycleChangeAllowed($actor, $membership, $validated['role'], $validated['status'], $additionalRoles);
            $this->ensureLastActiveOwnerRemains($barbershop, $membership, $validated['role'], $validated['status']);
            $losesBarberAccess = $membership->status === Membership::STATUS_ACTIVE && $membership->canWorkAsBarber()
                && ($validated['status'] !== Membership::STATUS_ACTIVE || ! $this->hasRole($validated['role'], $additionalRoles, Membership::ROLE_BARBER));
            if ($losesBarberAccess) {
                $barber = Barber::query()->where('barbershop_id', $barbershop->id)->where('user_id', $membership->user_id)->first();
                if ($barber !== null) {
                    $barberLifecycle->ensureCanStopWorking($barbershop, $barber, 'appointments');
                }
            }

            $membership->update(['role' => $validated['role'], 'status' => $validated['status']]);
            $this->syncAdditionalRoles($membership, $additionalRoles);
            $membership->setRelation('additionalRoles', $membership->additionalRoles()->get());
            $barberLifecycle->syncProfile($membership, $membership->status === Membership::STATUS_ACTIVE && $membership->canWorkAsBarber());

            return [true, $oldRoles, $oldStatus];
        });

        if ($saved) {
            $auditLogger->record('tenant.membership.updated', $actor, $subject, $barbershop->id, [
                'role' => $membership->role,
                'status' => $membership->status,
                'old_roles' => $this->serializeRoles($oldRoles),
                'new_roles' => $this->serializeRoles([$membership->role, ...$membership->additionalRoles->pluck('role')->all()]),
                'old_status' => $oldStatus,
                'new_status' => $membership->status,
            ], $request);
        }

        return redirect()->route('tenant.members.index', $barbershop)->with('status', 'Membresía actualizada correctamente.');
    }

    public function destroy(Request $request, Barbershop $barbershop, Membership $membership, SecurityAuditLogger $auditLogger, BarberRoleLifecycle $barberLifecycle): RedirectResponse
    {
        abort_unless($membership->barbershop_id === $barbershop->id, 404);

        $this->authorizeManagement($barbershop);
        $subject = User::query()->findOrFail($membership->user_id);
        [$role, $status, $oldRoles, $oldStatus] = [$membership->role, $membership->status, $membership->effectiveRoles(), $membership->status];
        $deleted = DB::transaction(function () use ($barbershop, $membership, $request, $barberLifecycle, &$role, &$status, &$oldRoles, &$oldStatus): bool {
            $barbershop->newQuery()->whereKey($barbershop->id)->lockForUpdate()->firstOrFail();
            $this->authorizeManagement($barbershop);
            $membership->refresh();
            $membership->load('additionalRoles');
            $oldRoles = [$membership->role, ...$membership->additionalRoles->pluck('role')->all()];
            $role = $membership->role;
            $status = $membership->status;
            $oldStatus = $membership->status;
            $this->assertLifecycleChangeAllowed($request->user(), $membership, Membership::ROLE_BARBER, Membership::STATUS_INACTIVE, []);
            if ($membership->status === Membership::STATUS_ACTIVE && $membership->canWorkAsBarber()) {
                $barber = Barber::query()->where('barbershop_id', $barbershop->id)->where('user_id', $membership->user_id)->first();
                if ($barber !== null) {
                    $barberLifecycle->ensureCanStopWorking($barbershop, $barber, 'appointments');
                }
            }
            $this->ensureLastActiveOwnerRemains($barbershop, $membership, Membership::ROLE_BARBER, Membership::STATUS_INACTIVE);
            $barberLifecycle->syncProfile($membership, false);

            return $membership->delete();
        });

        if ($deleted) {
            $auditLogger->record(
                'tenant.membership.deleted',
                $request->user(),
                $subject,
                $barbershop->id,
                [
                    'role' => $role,
                    'status' => $status,
                    'old_roles' => $this->serializeRoles($oldRoles),
                    'new_roles' => $this->serializeRoles([]),
                    'old_status' => $oldStatus,
                    'new_status' => '',
                ],
                $request,
            );
        }

        return redirect()
            ->route('tenant.members.index', $barbershop)
            ->with('status', 'Membresía eliminada correctamente.');
    }

    /** @param array<int, string> $roles */
    private function serializeRoles(array $roles): string
    {
        return json_encode($roles, JSON_THROW_ON_ERROR);
    }

    /** @param array<int, string> $additionalRoles */
    private function assertLifecycleChangeAllowed(?User $actor, Membership $membership, string $newRole, string $newStatus, array $additionalRoles): void
    {
        $isOwner = $this->isActiveOwner($actor, $membership->barbershop);
        $isOwnerTarget = $membership->exists && $membership->role === Membership::ROLE_OWNER;
        $keepsOwner = $newRole === Membership::ROLE_OWNER && $newStatus === Membership::STATUS_ACTIVE;

        if ($isOwnerTarget && ! $keepsOwner) {
            if (! $isOwner) {
                abort(403);
            }

            throw ValidationException::withMessages(['owner' => 'Debe existir al menos un propietario activo en la barbería.']);
        }

        if ($newRole === Membership::ROLE_OWNER
            && (! $membership->exists || $membership->role !== Membership::ROLE_OWNER)) {
            abort(403);
        }

        $currentAdmin = $membership->exists && $membership->canManageTenant();
        $nextAdmin = $newStatus === Membership::STATUS_ACTIVE && $this->hasRole($newRole, $additionalRoles, Membership::ROLE_ADMIN);
        if ($currentAdmin !== $nextAdmin && ! $isOwner) {
            abort(403);
        }

        if (! $isOwner && $membership->exists && ($currentAdmin || $isOwnerTarget)) {
            abort(403);
        }

        if (! $isOwner && ($newRole === Membership::ROLE_OWNER || $this->hasRole($newRole, $additionalRoles, Membership::ROLE_ADMIN))) {
            abort(403);
        }
    }

    /** @param array<int, string> $additionalRoles */
    private function hasRole(string $primaryRole, array $additionalRoles, string $role): bool
    {
        return $primaryRole === $role
            || in_array($role, $additionalRoles, true)
            || ($role === Membership::ROLE_ADMIN && $primaryRole === Membership::ROLE_OWNER);
    }

    /** @param array<int, string> $additionalRoles */
    private function syncAdditionalRoles(Membership $membership, array $additionalRoles): void
    {
        $membership->additionalRoles()->delete();
        foreach ($additionalRoles as $role) {
            $membership->additionalRoles()->create(['role' => $role]);
        }
    }

    private function authorizeManagement(Barbershop $barbershop): void
    {
        $user = request()->user();

        abort_unless($user !== null, 403);

        if ($user->is_platform_admin) {
            return;
        }

        $canManage = Membership::query()
            ->forTenantRole($barbershop, Membership::ROLE_ADMIN)
            ->where('user_id', $user->id)
            ->exists();

        abort_unless($canManage, 403);
    }

    private function isActiveOwner(?User $user, Barbershop $barbershop): bool
    {
        return $user !== null && $user->memberships()
            ->where('barbershop_id', $barbershop->id)
            ->where('status', Membership::STATUS_ACTIVE)
            ->where('role', Membership::ROLE_OWNER)
            ->exists();
    }

    private function ensureLastActiveOwnerRemains(Barbershop $barbershop, Membership $membership, string $newRole, string $newStatus): void
    {
        if (! $this->removesActiveOwner($membership, $newRole, $newStatus)) {
            return;
        }

        $activeOwners = Membership::query()
            ->where('barbershop_id', $barbershop->id)
            ->where('role', Membership::ROLE_OWNER)
            ->where('status', Membership::STATUS_ACTIVE)
            ->count();

        if ($activeOwners <= 1) {
            throw ValidationException::withMessages([
                'owner' => 'Debe existir al menos un propietario activo en la barbería.',
            ]);
        }
    }

    private function removesActiveOwner(Membership $membership, string $newRole, string $newStatus): bool
    {
        return $membership->exists
            && $membership->role === Membership::ROLE_OWNER
            && $membership->status === Membership::STATUS_ACTIVE
            && ($newRole !== Membership::ROLE_OWNER || $newStatus !== Membership::STATUS_ACTIVE);
    }

    /**
     * @return array<int, string>
     */
    private function roles(): array
    {
        return [
            Membership::ROLE_OWNER,
            Membership::ROLE_ADMIN,
            Membership::ROLE_BARBER,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function statuses(): array
    {
        return [
            Membership::STATUS_ACTIVE,
            Membership::STATUS_INACTIVE,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function roleLabels(): array
    {
        return [
            Membership::ROLE_OWNER => 'Propietario',
            Membership::ROLE_ADMIN => 'Administrador',
            Membership::ROLE_BARBER => 'Barbero',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function statusLabels(): array
    {
        return [
            Membership::STATUS_ACTIVE => 'Activa',
            Membership::STATUS_INACTIVE => 'Inactiva',
        ];
    }
}
