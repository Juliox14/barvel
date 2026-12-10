<?php

namespace App\Http\Controllers;

use App\Models\Barber;
use App\Models\Barbershop;
use App\Models\Membership;
use App\Models\User;
use App\Support\TableSort;
use App\Support\TenantDashboard;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class TenantCustomerController extends Controller
{
    public function index(Request $request, Barbershop $barbershop): View
    {
        /** @var User $user */
        $user = $request->user();
        $membership = TenantDashboard::membershipFor($user, $barbershop);

        if (! $user->is_platform_admin && ! $membership?->canManageTenant() && $membership?->canWorkAsBarber()) {
            return $this->barberCustomers($barbershop, $user, $membership);
        }

        abort_unless(
            $user->is_platform_admin || $membership?->canManageTenant() === true,
            403,
        );

        $sortColumns = [
            'name' => 'customers.name',
            'email' => 'customers.email',
            'phone' => 'customers.phone',
        ];
        $sortState = TableSort::state($request, $sortColumns, 'name');
        $customerQuery = $barbershop->customers()->getQuery();
        TableSort::apply($customerQuery, $sortColumns, $sortState['sort'], $sortState['direction']);
        $customers = $customerQuery->paginate(15, ['*'], 'customers_page')->withQueryString();

        return view('tenant.customers-index', [
            'barbershop' => $barbershop,
            'customers' => $customers,
            'sortState' => $sortState,
            'roleLabel' => TenantDashboard::roleLabel($membership),
            'canManageMembers' => true,
        ]);
    }

    public function personalIndex(Request $request, Barbershop $barbershop): View
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $membership = TenantDashboard::membershipFor($user, $barbershop);
        abort_unless($membership?->canWorkAsBarber() === true, 403);

        return $this->barberCustomers($barbershop, $user, $membership);
    }

    private function barberCustomers(Barbershop $barbershop, User $user, Membership $membership): View
    {
        $barber = Barber::query()
            ->where('barbershop_id', $barbershop->id)
            ->where('user_id', $user->id)
            ->where('active', true)
            ->first();
        $customers = $barber === null
            ? collect()
            : $barbershop->customers()
                ->whereHas('preference', fn ($query) => $query->where('preferences->preferred_barber_id', $barber->id))
                ->orderBy('customers.name')
                ->paginate(15, ['customers.*'], 'customers_page')
                ->withQueryString();

        return view('tenant.barber-customers-index', [
            'barbershop' => $barbershop,
            'customers' => $customers,
            'roleLabel' => TenantDashboard::roleLabel($membership),
            'canManageMembers' => false,
        ]);
    }
}
