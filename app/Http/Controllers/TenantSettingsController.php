<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateTenantSettingsRequest;
use App\Models\Barbershop;
use App\Models\Membership;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class TenantSettingsController extends Controller
{
    public function edit(Request $request, Barbershop $barbershop): View
    {
        $this->authorizeManager($request, $barbershop);

        return view('tenant.settings', [
            'barbershop' => $barbershop,
            'roleLabel' => 'Administración',
            'canManageMembers' => true,
        ]);
    }

    public function update(UpdateTenantSettingsRequest $request, Barbershop $barbershop): RedirectResponse
    {
        $validated = $request->validated();
        $settings = [
            'barbers_can_edit_service_prices' => $request->boolean('barbers_can_edit_service_prices'),
        ];
        if (array_key_exists('booking_assignment_policy', $validated)) {
            $settings['booking_assignment_policy'] = $validated['booking_assignment_policy'];
        }
        $barbershop->update($settings);

        return redirect()
            ->route('tenant.settings.edit', $barbershop)
            ->with('status', array_key_exists('booking_assignment_policy', $validated)
                ? 'La configuración de la barbería se actualizó correctamente.'
                : 'La configuración de precios se actualizó correctamente.');
    }

    private function authorizeManager(Request $request, Barbershop $barbershop): void
    {
        $user = $request->user();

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
}
