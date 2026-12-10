<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateBarberProfileRequest;
use App\Models\Barber;
use App\Models\Barbershop;
use App\Models\User;
use App\Support\TenantDashboard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class TenantBarberProfileController extends Controller
{
    public function edit(Request $request, Barbershop $barbershop): View
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $membership = TenantDashboard::membershipFor($user, $barbershop);
        abort_unless($membership?->canWorkAsBarber() === true, 403);

        $barber = $barbershop->barbers()->where('user_id', $user->id)->where('active', true)->first();
        abort_if($barber === null, 403);

        return view('tenant.barber-profile-edit', [
            'barbershop' => $barbershop,
            'barber' => $barber,
            'roleLabel' => TenantDashboard::roleLabel($membership),
        ]);
    }

    public function update(UpdateBarberProfileRequest $request, Barbershop $barbershop): RedirectResponse
    {
        $barber = Barber::query()
            ->where('barbershop_id', $barbershop->id)
            ->where('user_id', $request->user()->id)
            ->where('active', true)
            ->firstOrFail();
        $barber->update($request->validated());

        return redirect()->route('tenant.personal.profile.edit', $barbershop)
            ->with('status', 'Perfil profesional actualizado correctamente.');
    }
}
