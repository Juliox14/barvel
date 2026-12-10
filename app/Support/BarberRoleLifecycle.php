<?php

namespace App\Support;

use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Barbershop;
use App\Models\Membership;
use Illuminate\Validation\ValidationException;

final class BarberRoleLifecycle
{
    public function ensureCanStopWorking(Barbershop $barbershop, Barber $barber, string $errorKey): void
    {
        $barber = Barber::query()
            ->where('barbershop_id', $barbershop->id)
            ->whereKey($barber->id)
            ->lockForUpdate()
            ->firstOrFail();
        $now = now($barbershop->timezone)->format('Y-m-d H:i:s');
        $pendingAppointment = $barber->appointments()
            ->where('status', Appointment::STATUS_SCHEDULED)
            ->where('ends_at', '>', $now)
            ->orderBy('starts_at')
            ->orderBy('id')
            ->first(['id', 'starts_at']);

        if ($pendingAppointment !== null) {
            $agenda = route('tenant.appointments.index', [
                'barbershop' => $barbershop,
                'barber_id' => $barber->id,
                'date' => $pendingAppointment->starts_at->toDateString(),
                'appointment' => $pendingAppointment->id,
            ]);
            throw ValidationException::withMessages([
                $errorKey => ['No se puede retirar el acceso de barbero mientras existan citas pendientes o en curso. Resuelve las citas en '.$agenda.'.'],
            ]);
        }
    }

    public function syncProfile(Membership $membership, bool $canWorkAsBarber): void
    {
        $barbershop = $membership->barbershop;
        $barber = Barber::query()
            ->where('barbershop_id', $barbershop->id)
            ->where('user_id', $membership->user_id)
            ->lockForUpdate()
            ->first();

        if ($canWorkAsBarber) {
            if ($barber === null) {
                Barber::query()->create([
                    'barbershop_id' => $barbershop->id,
                    'user_id' => $membership->user_id,
                    'display_name' => $membership->user->name,
                    'active' => true,
                ]);
            }

            return;
        }

        if ($barber?->active) {
            $barber->update(['active' => false]);
        }
    }
}
