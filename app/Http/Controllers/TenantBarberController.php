<?php

namespace App\Http\Controllers;

use App\Models\Barber;
use App\Models\Barbershop;
use App\Models\Membership;
use App\Models\User;
use App\Notifications\BarberAccountInvitation;
use App\Support\BarberRoleLifecycle;
use App\Support\TableSort;
use App\Support\TenantDashboard;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class TenantBarberController extends Controller
{
    public function index(Request $request, Barbershop $barbershop): View
    {
        $this->authorizeManagement($barbershop);

        /** @var User $user */
        $user = $request->user();

        $sortColumns = [
            'member' => 'users.name',
            'display_name' => 'barbers.display_name',
            'status' => static function ($query, string $direction): void {
                $query->orderByRaw("CASE WHEN barbers.active = 1 THEN 'Activo' ELSE 'Inactivo' END {$direction}");
            },
        ];
        $sortState = TableSort::state($request, $sortColumns, 'status', 'desc');
        $barbersQuery = $barbershop->barbers()->getQuery()
            ->with('user')
            ->join('users', 'users.id', '=', 'barbers.user_id')
            ->select('barbers.*');
        if ($sortState['requested']) {
            TableSort::apply($barbersQuery, $sortColumns, $sortState['sort'], $sortState['direction']);
        } else {
            $barbersQuery->orderBy('barbers.active', 'desc')->orderBy('barbers.display_name')->orderBy('barbers.id');
        }
        $barbers = $barbersQuery->get();

        $eligibleMemberships = $barbershop->memberships()
            ->with('user')
            ->where('memberships.status', Membership::STATUS_ACTIVE)
            ->whereIn('memberships.role', $this->schedulableRoles())
            ->whereDoesntHave('user.barberProfiles', function ($query) use ($barbershop): void {
                $query->where('barbers.barbershop_id', $barbershop->id);
            })
            ->join('users', 'users.id', '=', 'memberships.user_id')
            ->orderBy('users.name')
            ->select('memberships.*')
            ->get();

        return view('tenant.barbers-index', [
            'barbershop' => $barbershop,
            'barbers' => $barbers,
            'mayChangeManagedProfiles' => $this->isActiveOwner($user, $barbershop),
            'managedProfileUsers' => $barbershop->memberships()->where(function ($query): void {
                $query->whereIn('role', [Membership::ROLE_OWNER, Membership::ROLE_ADMIN])
                    ->orWhereHas('additionalRoles', fn ($roles) => $roles->where('role', Membership::ROLE_ADMIN));
            })->pluck('user_id')->flip(),
            'sortState' => $sortState,
            'eligibleMemberships' => $eligibleMemberships,
            'roleLabel' => TenantDashboard::roleLabel(TenantDashboard::membershipFor($user, $barbershop)),
            'canManageMembers' => true,
        ]);
    }

    public function store(Request $request, Barbershop $barbershop): RedirectResponse
    {
        $this->authorizeManagement($barbershop);

        $validated = $request->validate([
            'user_id' => ['required', 'integer', Rule::exists(User::class, 'id')],
            'display_name' => ['required', 'string', 'max:255'],
        ]);

        $this->validateSchedulableMembership($barbershop, (int) $validated['user_id']);
        $this->validateUniqueProfile($barbershop, (int) $validated['user_id']);

        try {
            DB::transaction(function () use ($barbershop, $validated, $request): void {
                $barbershop->newQuery()->whereKey($barbershop->id)->lockForUpdate()->firstOrFail();
                $membership = Membership::query()
                    ->where('barbershop_id', $barbershop->id)
                    ->where('user_id', (int) $validated['user_id'])
                    ->where('status', Membership::STATUS_ACTIVE)
                    ->lockForUpdate()
                    ->firstOrFail();
                $isOwnerActor = $this->isActiveOwner($request->user(), $barbershop);
                if ($membership->canManageTenant() && ! $isOwnerActor && ! $request->user()?->is_platform_admin) {
                    abort(403);
                }

                if (! $membership->canWorkAsBarber()) {
                    $membership->additionalRoles()->create(['role' => Membership::ROLE_BARBER]);
                }

                Barber::query()->create([
                    'barbershop_id' => $barbershop->id,
                    'user_id' => (int) $validated['user_id'],
                    'display_name' => $validated['display_name'],
                    'active' => true,
                ]);
            });
        } catch (QueryException) {
            throw ValidationException::withMessages([
                'user_id' => 'Esta persona ya tiene un perfil de barbero en la barbería.',
            ])->errorBag('default');
        }

        return redirect()
            ->route('tenant.barbers.index', $barbershop)
            ->with('status', 'Perfil de barbero creado correctamente.');
    }

    public function invite(Request $request, Barbershop $barbershop): RedirectResponse
    {
        $this->authorizeManagement($barbershop);

        $validated = $request->validate([
            'account_name' => ['required', 'string', 'max:255'],
            'account_email' => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique(User::class, 'email')],
            'agenda_name' => ['required', 'string', 'max:255'],
        ], [
            'account_email.unique' => 'Este correo ya tiene una cuenta y no se puede invitar como una cuenta nueva.',
        ]);

        $barberUser = DB::transaction(function () use ($barbershop, $validated): User {
            $user = User::query()->create([
                'name' => $validated['account_name'],
                'email' => $validated['account_email'],
                'password' => Str::random(64),
                'role' => 'client',
            ]);

            $barbershop->memberships()->create([
                'user_id' => $user->id,
                'role' => Membership::ROLE_BARBER,
                'status' => Membership::STATUS_ACTIVE,
            ]);

            $barbershop->barbers()->create([
                'user_id' => $user->id,
                'display_name' => $validated['agenda_name'],
                'active' => true,
            ]);

            return $user;
        });

        $token = Password::broker()->createToken($barberUser);
        $barberUser->notify(new BarberAccountInvitation($token, $barbershop->name));

        return redirect()
            ->route('tenant.barbers.index', $barbershop)
            ->with('status', 'Cuenta y perfil creados. Se generó una invitación para '.$barberUser->email.'.');
    }

    public function update(Request $request, Barbershop $barbershop, Barber $barber, BarberRoleLifecycle $barberLifecycle): RedirectResponse
    {
        abort_unless($barber->barbershop_id === $barbershop->id, 404);

        $this->authorizeManagement($barbershop);

        $validated = $request->validate([
            'display_name' => ['required', 'string', 'max:255'],
            'active' => ['required', 'boolean'],
        ]);
        DB::transaction(function () use ($barbershop, $barber, $validated, $barberLifecycle, $request): void {
            $barbershop->newQuery()->whereKey($barbershop->id)->lockForUpdate()->firstOrFail();
            $membership = Membership::query()
                ->where('barbershop_id', $barbershop->id)
                ->where('user_id', $barber->user_id)
                ->lockForUpdate()
                ->first();
            $currentBarber = Barber::query()->where('barbershop_id', $barbershop->id)->whereKey($barber->id)->lockForUpdate()->firstOrFail();
            $isOwnerActor = $this->isActiveOwner($request->user(), $barbershop);

            if ($membership?->canManageTenant()
                && (bool) $validated['active'] !== $currentBarber->active
                && ! $isOwnerActor) {
                abort(403);
            }
            if (! $validated['active'] && $currentBarber->active) {
                $barberLifecycle->ensureCanStopWorking($barbershop, $currentBarber, 'appointments');
            }

            $currentBarber->update([
                'display_name' => $validated['display_name'],
                'active' => (bool) $validated['active'],
            ]);
        });

        return redirect()
            ->route('tenant.barbers.index', $barbershop)
            ->with('status', 'Perfil de barbero actualizado correctamente.');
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

    private function validateSchedulableMembership(Barbershop $barbershop, int $userId): void
    {
        $hasMembership = Membership::query()
            ->where('barbershop_id', $barbershop->id)
            ->where('user_id', $userId)
            ->where('status', Membership::STATUS_ACTIVE)
            ->whereIn('role', $this->schedulableRoles())
            ->exists();

        if (! $hasMembership) {
            throw ValidationException::withMessages([
                'user_id' => 'Selecciona un miembro activo de esta barbería con rol operativo.',
            ]);
        }
    }

    private function validateUniqueProfile(Barbershop $barbershop, int $userId): void
    {
        $exists = Barber::query()
            ->where('barbershop_id', $barbershop->id)
            ->where('user_id', $userId)
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'user_id' => 'Esta persona ya tiene un perfil de barbero en la barbería.',
            ]);
        }
    }

    /**
     * @return array<int, string>
     */
    private function schedulableRoles(): array
    {
        return [
            Membership::ROLE_OWNER,
            Membership::ROLE_ADMIN,
            Membership::ROLE_BARBER,
        ];
    }
}
