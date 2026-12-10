<?php

namespace App\Http\Controllers;

use App\Models\Barber;
use App\Models\Barbershop;
use App\Models\User;
use App\Support\TenantDashboard;
use App\Support\TenantDashboardData;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class TenantDashboardController extends Controller
{
    public function __invoke(Request $request, Barbershop $barbershop, TenantDashboardData $dashboardData): View
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $membership = TenantDashboard::membershipFor($user, $barbershop);
        $canManageMembers = $user->is_platform_admin || $membership?->canManageTenant() === true;
        $hasBarberRole = $membership?->canWorkAsBarber() === true;
        abort_unless($canManageMembers || $hasBarberRole, 403);

        $personalBarber = $hasBarberRole ? Barber::query()
            ->where('barbershop_id', $barbershop->id)
            ->where('user_id', $user->id)
            ->where('active', true)
            ->first() : null;

        return view('dashboards.tenant', [
            'barbershop' => $barbershop,
            'roleLabel' => TenantDashboard::roleLabel($membership),
            'canManageMembers' => $canManageMembers,
            'businessDashboard' => $canManageMembers
                ? $dashboardData->build($barbershop, $user, $membership, null, true, 'business')
                : null,
            'personalDashboard' => ! $canManageMembers || $personalBarber !== null
                ? $dashboardData->build($barbershop, $user, $membership, $personalBarber, $canManageMembers, 'personal')
                : null,
        ]);
    }
}
