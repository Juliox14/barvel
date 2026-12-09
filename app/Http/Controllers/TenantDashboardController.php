<?php

namespace App\Http\Controllers;

use App\Models\Barber;
use App\Models\Barbershop;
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
        $personalBarber = Barber::query()
            ->where('barbershop_id', $barbershop->id)
            ->where('user_id', $user->id)
            ->where('active', true)
            ->first();
        $defaultMode = $canManageMembers ? 'business' : 'personal';
        $mode = $validated['view'] ?? $defaultMode;

        if ($mode === 'business') {
            abort_unless($canManageMembers, 403);
        } else {
            abort_unless($canManageMembers || $membership?->canWorkAsBarber() === true, 403);
            abort_unless(! $canManageMembers || $personalBarber !== null, 403);
        }

        return view('dashboards.tenant', [
            'barbershop' => $barbershop,
            'roleLabel' => TenantDashboard::roleLabel($membership),
            'canManageMembers' => $canManageMembers,
            'dashboard' => $dashboardData->build($barbershop, $user, $membership, $personalBarber, $canManageMembers, $mode),
        ]);
    }
}
