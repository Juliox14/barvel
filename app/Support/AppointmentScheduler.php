<?php

namespace App\Support;

use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Barbershop;
use App\Models\Customer;
use App\Models\Service;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AppointmentScheduler
{
    public function __construct(private ServicePriceResolver $priceResolver) {}

    public function schedule(
        Barbershop $barbershop,
        Barber $barber,
        Service $service,
        ?Customer $customer,
        CarbonInterface $startsAt,
        ?string $expectedPrice = null,
    ): Appointment {
        $endsAt = $startsAt->copy()->addMinutes((int) $service->duration_minutes);

        return DB::transaction(function () use ($barbershop, $barber, $service, $customer, $startsAt, $endsAt, $expectedPrice): Appointment {
            $barber = Barber::query()->whereKey($barber->id)->lockForUpdate()->firstOrFail();
            $this->validate($barbershop, $barber, $service, $customer, $startsAt, $endsAt);
            $price = $this->priceResolver->resolve($barbershop, $barber, $service);

            if ($expectedPrice !== null && $price !== $expectedPrice) {
                throw ValidationException::withMessages([
                    'slot' => ['El precio del servicio cambió. Revisa un nuevo resumen antes de confirmar.'],
                ]);
            }

            return Appointment::create([
                'barbershop_id' => $barbershop->id,
                'barber_id' => $barber->id,
                'service_id' => $service->id,
                'customer_id' => $customer?->id,
                'price' => $price,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'status' => Appointment::STATUS_SCHEDULED,
            ]);
        });
    }

    public function reschedule(
        Appointment $appointment,
        CarbonInterface $startsAt,
        bool $requireFutureStart = true,
        ?Barber $targetBarber = null,
        bool $preserveDuration = false,
    ): Appointment {
        return DB::transaction(function () use ($appointment, $startsAt, $requireFutureStart, $targetBarber, $preserveDuration): Appointment {
            $barberIds = collect([$appointment->barber_id, $targetBarber?->id])
                ->filter()
                ->unique()
                ->sort()
                ->values();
            $lockedBarbers = Barber::query()
                ->whereIn('id', $barberIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $appointment = Appointment::query()->whereKey($appointment->id)->lockForUpdate()->firstOrFail();
            if (! $lockedBarbers->has($appointment->barber_id)) {
                throw ValidationException::withMessages(['starts_at' => 'La cita fue modificada por otra persona. Actualiza la agenda antes de reprogramar.']);
            }

            if ($appointment->status !== Appointment::STATUS_SCHEDULED) {
                abort(404);
            }

            $barbershop = $appointment->barbershop;
            abort_unless($appointment->barbershop_id === $barbershop->id, 404);
            $barberId = $targetBarber?->id ?? $appointment->barber_id;
            $barber = $lockedBarbers->get($barberId);
            abort_unless($barber !== null, 404);
            $service = $barbershop->services()->whereKey($appointment->service_id)->firstOrFail();
            $durationMinutes = $preserveDuration
                ? (int) $appointment->starts_at->diffInMinutes($appointment->ends_at)
                : (int) $service->duration_minutes;
            $endsAt = $startsAt->copy()->addMinutes($durationMinutes);

            if ($targetBarber !== null && ! $barber->services()->whereKey($service->id)->exists()) {
                throw ValidationException::withMessages([
                    'barber_id' => ['El barbero seleccionado no ofrece este servicio.'],
                ]);
            }

            $this->validate(
                $barbershop,
                $barber,
                $service,
                $appointment->customer,
                $startsAt,
                $endsAt,
                $appointment->id,
                $requireFutureStart,
            );

            $appointment->update(['barber_id' => $barber->id, 'starts_at' => $startsAt, 'ends_at' => $endsAt]);

            return $appointment;
        });
    }

    private function validate(
        Barbershop $barbershop,
        Barber $barber,
        Service $service,
        ?Customer $customer,
        CarbonInterface $startsAt,
        CarbonInterface $endsAt,
        ?int $ignoreAppointmentId = null,
        bool $requireFutureStart = true,
    ): void {
        $errors = [];

        if ($barber->barbershop_id !== $barbershop->id || ! $barber->isBookable()) {
            $errors['barber'] = ['Selecciona un barbero activo de esta barbería.'];
        }

        if ($service->barbershop_id !== $barbershop->id || ! $service->active) {
            $errors['service'] = ['Selecciona un servicio activo de esta barbería.'];
        } elseif ($ignoreAppointmentId === null && ! $barber->services()->whereKey($service->id)->exists()) {
            $errors['service'] = ['El barbero seleccionado no ofrece este servicio.'];
        }

        if ($customer !== null && $customer->barbershop_id !== $barbershop->id) {
            $errors['customer'] = ['Selecciona un cliente de esta barbería.'];
        }

        if ($startsAt->minute % 15 !== 0 || $startsAt->second !== 0) {
            $errors['starts_at'] = ['La cita debe comenzar en un bloque de 15 minutos.'];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        if ($requireFutureStart && $startsAt->lessThanOrEqualTo(now($barbershop->timezone))) {
            throw ValidationException::withMessages([
                'starts_at' => ['La cita debe programarse en una fecha y hora futuras.'],
            ]);
        }

        $this->validateBusinessHourBounds($barbershop, $startsAt, $endsAt);
        $this->validateBarberAvailabilityBounds($barber, $startsAt, $endsAt);
        $this->validateNoActiveOverlap($barber, $startsAt, $endsAt, $ignoreAppointmentId);
    }

    private function validateBusinessHourBounds(Barbershop $barbershop, CarbonInterface $startsAt, CarbonInterface $endsAt): void
    {
        $businessHour = $barbershop->businessHours()
            ->where('weekday', $startsAt->dayOfWeek)
            ->where('closed', false)
            ->first();

        if ($businessHour === null || $businessHour->opens_at === null || $businessHour->closes_at === null) {
            throw ValidationException::withMessages([
                'starts_at' => ['La cita debe estar dentro del horario de negocio del día seleccionado.'],
            ]);
        }

        if (! $this->timeWindowContains($businessHour->opens_at, $businessHour->closes_at, $startsAt, $endsAt)) {
            throw ValidationException::withMessages([
                'starts_at' => ['La cita debe estar dentro del horario de negocio del día seleccionado.'],
            ]);
        }
    }

    private function validateBarberAvailabilityBounds(Barber $barber, CarbonInterface $startsAt, CarbonInterface $endsAt): void
    {
        $availability = $barber->availabilities()
            ->where('weekday', $startsAt->dayOfWeek)
            ->where('active', true)
            ->first();

        if ($availability === null || ! $this->timeWindowContains($availability->starts_at, $availability->ends_at, $startsAt, $endsAt)) {
            throw ValidationException::withMessages([
                'starts_at' => ['La cita debe estar dentro de la disponibilidad activa del barbero.'],
            ]);
        }
    }

    private function validateNoActiveOverlap(Barber $barber, CarbonInterface $startsAt, CarbonInterface $endsAt, ?int $ignoreAppointmentId = null): void
    {
        $overlaps = $barber->appointments()
            ->where('status', Appointment::STATUS_SCHEDULED)
            ->where('starts_at', '<', $endsAt)
            ->where('ends_at', '>', $startsAt)
            ->when($ignoreAppointmentId !== null, fn ($query) => $query->where('id', '!=', $ignoreAppointmentId))
            ->lockForUpdate()
            ->exists();

        if ($overlaps) {
            throw ValidationException::withMessages([
                'starts_at' => ['El barbero ya tiene una cita activa en ese horario.'],
            ]);
        }
    }

    private function timeWindowContains(string $windowStart, string $windowEnd, CarbonInterface $startsAt, CarbonInterface $endsAt): bool
    {
        $appointmentStart = $startsAt->format('H:i');
        $appointmentEnd = $endsAt->format('H:i');

        return $appointmentStart >= mb_substr($windowStart, 0, 5)
            && $appointmentEnd <= mb_substr($windowEnd, 0, 5);
    }
}
