<?php

namespace App\Http\Controllers;

use App\Models\Barbershop;
use App\Models\Membership;
use App\Models\User;
use App\Support\TenantDashboard;
use App\Support\TenantDashboardData;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class TenantDashboardController extends Controller
{
    public function __invoke(Request $request, Barbershop $barbershop, TenantDashboardData $dashboardData): View
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $validated = $request->validate([
            'view' => ['sometimes', 'string', Rule::in(['business', 'personal'])],
        ]);
        $membership = TenantDashboard::membershipFor($user, $barbershop);
        $canManageMembers = $user->is_platform_admin || $membership?->canManageTenant() === true;
        $canWorkAsBarber = $membership?->canWorkAsBarber() === true;
        $personalBarber = $canWorkAsBarber
            ? $barbershop->barbers()->where('user_id', $user->id)->where('active', true)->first()
            : null;
        $canSwitch = $canManageMembers && $personalBarber !== null;
        $defaultMode = $canManageMembers ? 'business' : 'personal';
        $mode = $validated['view'] ?? $defaultMode;

        if ($mode === 'business') {
            abort_unless($canManageMembers, 403);
        } else {
            abort_unless($canManageMembers ? $canSwitch : $canWorkAsBarber, 403);
        }

        return view('dashboards.tenant', [
            'barbershop' => $barbershop,
            'roleLabel' => $mode === 'personal' ? 'Barbero' : ($membership?->role === Membership::ROLE_BARBER
                ? 'Administrador'
                : TenantDashboard::roleLabel($membership)),
            'managementRoleLabel' => $membership?->role === Membership::ROLE_OWNER ? 'Propietario' : 'Administrador',
            'canManageMembers' => $mode === 'business',
            'dashboard' => $dashboardData->build($barbershop, $user, $membership, $personalBarber, $canSwitch, $mode),
        ]);
    }
}
