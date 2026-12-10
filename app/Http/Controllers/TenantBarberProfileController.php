<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateBarberProfileRequest;
use App\Models\Barber;
use App\Models\Barbershop;
use Illuminate\Http\RedirectResponse;

final class TenantBarberProfileController extends Controller
{
    public function update(UpdateBarberProfileRequest $request, Barbershop $barbershop): RedirectResponse
    {
        $barber = Barber::query()
            ->where('barbershop_id', $barbershop->id)
            ->where('user_id', $request->user()->id)
            ->where('active', true)
            ->firstOrFail();
        $barber->update($request->validated());

        return back()->with('status', 'Perfil profesional actualizado correctamente.');
    }
}
