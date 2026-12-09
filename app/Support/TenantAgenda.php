<?php

namespace App\Support;

use App\Models\Appointment;
use App\Models\AppointmentEvent;
use App\Models\Barber;
use App\Models\Barbershop;
use App\Models\Service;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class TenantAgenda
{
    /**
     * @param  Collection<int, Barber>  $barbers
     * @param  Collection<int, Service>  $services
     * @return array<string, mixed>
     */
    public function build(
        Barbershop $barbershop,
        string $date,
        string $view,
        ?int $barberId,
        ?int $serviceId,
        ?string $status,
        bool $canManage,
        bool $canCreate,
        Collection $barbers,
        Collection $services,
        array $sortState,
        bool $personal = false,
    ): array {
        $zone = $barbershop->timezone;
        $selectedDate = CarbonImmutable::parse($date, $zone);
        $rangeStart = $view === 'week' ? $selectedDate->startOfWeek() : $selectedDate;
        $rangeEnd = $view === 'week' ? $selectedDate->endOfWeek() : $selectedDate;
        $visibleBarberIds = $barbers->pluck('id')->all();
        $selectedBarberIds = $barberId !== null ? [$barberId] : $visibleBarberIds;
        $appointments = $barbershop->appointments()
            ->with(['barber', 'service', 'customer', ...($canManage ? ['events'] : [])])
            ->whereDate('starts_at', '>=', $rangeStart->toDateString())
            ->whereDate('starts_at', '<=', $rangeEnd->toDateString())
            ->when(! $canManage, fn ($query) => $query->whereIn('barber_id', $visibleBarberIds))
            ->orderBy('starts_at')->orderBy('id')->get();
        $filteredAppointments = $appointments
            ->when($barberId !== null, fn ($items) => $items->where('barber_id', $barberId))
            ->when($serviceId !== null, fn ($items) => $items->where('service_id', $serviceId))
            ->when($status !== null, fn ($items) => $items->where('status', $status))
            ->sort(function (Appointment $left, Appointment $right) use ($sortState): int {
                $direction = $sortState['requested'] ? $sortState['direction'] : 'asc';
                $column = match ($sortState['sort']) {
                    'customer' => [$left->customer?->name ?? '', $right->customer?->name ?? ''],
                    'service' => [$left->service->name, $right->service->name],
                    'barber' => [$left->barber->display_name, $right->barber->display_name],
                    default => [$left->getRawOriginal('starts_at'), $right->getRawOriginal('starts_at')],
                };
                $comparison = strnatcasecmp((string) $column[0], (string) $column[1]);
                if ($comparison === 0) {
                    $comparison = $left->id <=> $right->id;
                }

                return $direction === 'desc' ? -$comparison : $comparison;
            })
            ->values();
        $scheduled = $appointments->where('status', Appointment::STATUS_SCHEDULED);
        $businessHours = $barbershop->businessHours()->get()->keyBy('weekday');
        $days = [];
        for ($day = $rangeStart; $day->lessThanOrEqualTo($rangeEnd); $day = $day->addDay()) {
            $businessHour = $businessHours->get($day->dayOfWeek);
            $businessStart = $businessHour !== null && ! $businessHour->closed && $businessHour->opens_at !== null
                ? $this->minutes($businessHour->opens_at) : null;
            $businessEnd = $businessHour !== null && ! $businessHour->closed && $businessHour->closes_at !== null
                ? $this->minutes($businessHour->closes_at) : null;
            $windows = [];
            foreach ($barbers as $barber) {
                $availability = $barber->availabilities->firstWhere('weekday', $day->dayOfWeek);
                if ($businessStart === null || $businessEnd === null || $availability === null || ! $availability->active) {
                    continue;
                }
                $start = max($businessStart, $this->minutes($availability->starts_at));
                $end = min($businessEnd, $this->minutes($availability->ends_at));
                if ($start < $end) {
                    $windows[] = ['barber_id' => $barber->id, 'start' => $start, 'end' => $end];
                }
            }
            $days[] = [
                'date' => $day->toDateString(),
                'label' => $day->locale(app()->getLocale())->isoFormat('ddd D MMM'),
                'closed' => $businessStart === null || $businessEnd === null,
                'opens_at' => $businessStart,
                'closes_at' => $businessEnd,
                'windows' => $windows,
            ];
        }

        $busy = $scheduled->map(fn (Appointment $appointment): array => [
            'id' => $appointment->id,
            'barber_id' => $appointment->barber_id,
            'date' => substr($appointment->getRawOriginal('starts_at'), 0, 10),
            'start' => $this->minutes(substr($appointment->getRawOriginal('starts_at'), 11, 5)),
            'end' => $this->minutes(substr($appointment->getRawOriginal('ends_at'), 11, 5)),
        ])->values()->all();
        $dayAppointments = $appointments->filter(fn (Appointment $appointment): bool => substr($appointment->getRawOriginal('starts_at'), 0, 10) === $date
                && ($barberId === null || $appointment->barber_id === $barberId));
        $metricAppointments = $view === 'week'
            ? $appointments->filter(fn (Appointment $appointment): bool => $barberId === null || $appointment->barber_id === $barberId)
            : $dayAppointments;
        $metricDays = $view === 'week'
            ? $days
            : array_values(array_filter($days, fn (array $day): bool => $day['date'] === $date));
        $availableMinutes = 0;
        $occupiedMinutes = 0;
        $occupiedAppointments = $metricAppointments->whereIn('status', [Appointment::STATUS_SCHEDULED, Appointment::STATUS_COMPLETED]);
        foreach ($metricDays as $metricDay) {
            $metricWindows = array_values(array_filter(
                $metricDay['windows'],
                fn (array $window): bool => in_array($window['barber_id'], $selectedBarberIds, true),
            ));
            $availableMinutes += array_sum(array_map(
                fn (array $window): int => $window['end'] - $window['start'],
                $metricWindows,
            ));
            $occupiedMinutes += $this->occupiedMinutes($occupiedAppointments, $metricDay['date'], $metricWindows);
        }

        return [
            'date' => $date,
            'view' => $view,
            'timezone' => $zone,
            'locale' => str_replace('_', '-', app()->getLocale()),
            'today' => now($zone)->toDateString(),
            'now' => now($zone)->format('Y-m-d\TH:i'),
            'range' => [
                'start' => $rangeStart->toDateString(),
                'end' => $rangeEnd->toDateString(),
                'label' => $view === 'week'
                    ? $rangeStart->locale(app()->getLocale())->isoFormat('D MMM').' – '.$rangeEnd->locale(app()->getLocale())->isoFormat('D MMM YYYY')
                    : $selectedDate->locale(app()->getLocale())->isoFormat('dddd D MMMM YYYY'),
            ],
            'filters' => ['barber_id' => $barberId, 'service_id' => $serviceId, 'status' => $status],
            'permissions' => ['manage' => $canManage, 'create' => $canCreate],
            'metrics' => [
                'total' => $metricAppointments->count(),
                'completed' => $metricAppointments->where('status', Appointment::STATUS_COMPLETED)->count(),
                'occupancy' => $availableMinutes > 0 ? round($occupiedMinutes / $availableMinutes * 100, 1) : 0,
                'available_minutes' => $availableMinutes,
                'occupied_minutes' => $occupiedMinutes,
            ],
            'barbers' => $barbers->map(fn (Barber $barber): array => array_filter([
                'id' => $barber->id,
                'name' => $barber->display_name,
                'avatar' => $barber->user?->avatar_url,
            ], fn ($value): bool => $value !== null))->values()->all(),
            'services' => $services->map(fn (Service $service): array => [
                'id' => $service->id,
                'name' => $service->name,
                'barber_ids' => array_values(array_intersect($visibleBarberIds, $service->barbers->modelKeys())),
                'duration_minutes' => (int) $service->duration_minutes,
            ])->values()->all(),
            'customers' => $canCreate ? $barbershop->customers()->orderBy('name')->get(['id', 'name'])->toArray() : [],
            'days' => $days,
            'busy' => $busy,
            'appointments' => $filteredAppointments->map(fn (Appointment $appointment): array => $this->appointmentPayload($appointment, $barbershop, $canManage, $personal))->all(),
        ];
    }

    private function appointmentPayload(Appointment $appointment, Barbershop $barbershop, bool $canManage, bool $personal): array
    {
        $startsAt = $appointment->getRawOriginal('starts_at');
        $endsAt = $appointment->getRawOriginal('ends_at');
        $recoverableEvents = $canManage ? $appointment->events->filter(fn (AppointmentEvent $event): bool => app(AppointmentRestoration::class)->isRecoverable($event)
                && $event->getRawOriginal('after_starts_at') === $appointment->getRawOriginal('starts_at')
                && $event->after_status === $appointment->status) : collect();

        $payload = [
            'id' => $appointment->id,
            'barber_id' => $appointment->barber_id,
            'service_id' => $appointment->service_id,
            'status' => $appointment->status,
            'status_label' => match ($appointment->status) {
                Appointment::STATUS_SCHEDULED => 'Programada',
                Appointment::STATUS_COMPLETED => 'Completada',
                Appointment::STATUS_CANCELLED => 'Cancelada',
                Appointment::STATUS_NO_SHOW => 'No asistió',
                default => $appointment->status,
            },
            'customer_name' => $appointment->customer?->name ?? 'Cliente sin registrar',
            'customer_phone' => $appointment->customer?->phone,
            'customer_email' => $appointment->customer?->email,
            'service_name' => $appointment->service->name,
            'barber_name' => $appointment->barber->display_name,
            'date' => substr($startsAt, 0, 10),
            'start' => $this->minutes(substr($startsAt, 11, 5)),
            'end' => $this->minutes(substr($endsAt, 11, 5)),
            'starts_at' => str_replace(' ', 'T', substr($startsAt, 0, 16)),
            'ends_at' => str_replace(' ', 'T', substr($endsAt, 0, 16)),
            'duration_minutes' => (int) (CarbonImmutable::parse($startsAt)->diffInMinutes(CarbonImmutable::parse($endsAt))),
            'price' => $appointment->price,
            'notes' => $appointment->notes ?? null,
            'can_reschedule' => $appointment->status === Appointment::STATUS_SCHEDULED,
            'can_complete' => $appointment->status === Appointment::STATUS_SCHEDULED && $appointment->hasStarted($barbershop->timezone),
            'can_no_show' => $appointment->status === Appointment::STATUS_SCHEDULED && $appointment->hasStarted($barbershop->timezone),
            'can_cancel' => $appointment->status === Appointment::STATUS_SCHEDULED,
            'urls' => [
                'reschedule' => route($personal ? 'tenant.personal.appointments.reschedule' : 'tenant.appointments.reschedule', [$barbershop, $appointment], false),
                'complete' => route($personal ? 'tenant.personal.appointments.complete' : 'tenant.appointments.complete', [$barbershop, $appointment], false),
                'no_show' => route($personal ? 'tenant.personal.appointments.no-show' : 'tenant.appointments.no-show', [$barbershop, $appointment], false),
                'cancel' => route($personal ? 'tenant.personal.appointments.cancel' : 'tenant.appointments.cancel', [$barbershop, $appointment], false),
            ],
        ];
        if ($canManage) {
            $payload['history'] = $recoverableEvents->map(fn (AppointmentEvent $event): array => [
                'id' => $event->id,
                'label' => $event->label(),
                'before_starts_at' => $event->getRawOriginal('before_starts_at'),
                'after_starts_at' => $event->getRawOriginal('after_starts_at'),
                'before_status' => $event->before_status,
                'after_status' => $event->after_status,
                'url' => route('tenant.appointments.restore.show', [$barbershop, $appointment, 'event' => $event->id], false),
            ])->values()->all();
        }

        return $payload;
    }

    private function minutes(string $time): int
    {
        [$hours, $minutes] = array_map('intval', explode(':', substr($time, 0, 5)));

        return $hours * 60 + $minutes;
    }

    /**
     * @param  Collection<int, Appointment>  $appointments
     * @param  array<int, array{barber_id: int, start: int, end: int}>  $windows
     */
    private function occupiedMinutes(Collection $appointments, string $date, array $windows): int
    {
        $windowsByBarber = collect($windows)->groupBy('barber_id');
        $intervalsByBarber = [];
        foreach ($appointments as $appointment) {
            $startsAt = $appointment->getRawOriginal('starts_at');
            if (substr($startsAt, 0, 10) !== $date) {
                continue;
            }
            $appointmentStart = $this->minutes(substr($startsAt, 11, 5));
            $appointmentEnd = $this->minutes(substr($appointment->getRawOriginal('ends_at'), 11, 5));
            foreach ($windowsByBarber->get($appointment->barber_id, []) as $window) {
                $occupiedStart = max($appointmentStart, $window['start']);
                $occupiedEnd = min($appointmentEnd, $window['end']);
                if ($occupiedStart < $occupiedEnd) {
                    $intervalsByBarber[$appointment->barber_id][] = [$occupiedStart, $occupiedEnd];
                }
            }
        }

        $occupiedMinutes = 0;
        foreach ($intervalsByBarber as $intervals) {
            usort($intervals, fn (array $left, array $right): int => $left[0] <=> $right[0]);
            $currentEnd = null;
            foreach ($intervals as [$start, $end]) {
                if ($currentEnd === null || $start >= $currentEnd) {
                    $occupiedMinutes += $end - $start;
                } elseif ($end > $currentEnd) {
                    $occupiedMinutes += $end - $currentEnd;
                }
                $currentEnd = max($currentEnd ?? $end, $end);
            }
        }

        return $occupiedMinutes;
    }
}
