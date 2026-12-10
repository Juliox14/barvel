<?php

namespace App\Support;

use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Barbershop;
use App\Models\BusinessHour;
use App\Models\Membership;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

final class TenantDashboardData
{
    public function __construct(private ModuleContainment $containment) {}

    /** @return array<string, mixed> */
    public function build(
        Barbershop $barbershop,
        User $user,
        ?Membership $membership,
        ?Barber $personalBarber,
        bool $canManageMembers,
        string $mode,
    ): array {
        $timezone = $barbershop->timezone;
        $now = CarbonImmutable::now($timezone);
        $today = $now->toDateString();
        $businessHours = $barbershop->businessHours()->get()->keyBy('weekday');
        $barbers = $mode === 'business'
            ? $barbershop->barbers()->where('active', true)->with(['user', 'availabilities'])->orderBy('display_name')->get()
            : ($personalBarber === null ? new Collection : new Collection([$personalBarber->loadMissing(['user', 'availabilities'])]));
        $appointments = $this->appointmentsFor($barbershop, $today, $mode, $personalBarber);
        $dashboardAppointments = $mode === 'business'
            ? $appointments->filter(fn (Appointment $appointment): bool => $appointment->status === Appointment::STATUS_SCHEDULED
                && CarbonImmutable::parse($appointment->getRawOriginal('ends_at'), $timezone)->greaterThan($now))->values()
            : $appointments;
        $workingSchedules = $this->workingSchedules($barbers, $businessHours, $now);
        $metrics = $this->metrics($appointments, $workingSchedules, $barbers, $mode, $today, $timezone, $now);
        $appointmentRows = $dashboardAppointments->map(fn (Appointment $appointment): array => $this->appointmentRow(
            $appointment,
            $barbershop,
            $now,
            $mode === 'personal' && $canManageMembers ? $personalBarber?->id : null,
        ))->all();
        $next = $this->nextAppointment($dashboardAppointments, $now);
        $schedule = $this->schedule($barbershop, $personalBarber, $workingSchedules, $businessHours, $appointments, $today, $mode, $now, $timezone);
        $emptyHero = $next === null ? $this->emptyHero($personalBarber, $schedule, $appointments, $mode, $now) : null;
        $links = $this->links($barbershop, $mode, $canManageMembers, $personalBarber, $today);
        $attention = $mode === 'business'
            ? $this->attention($barbershop, $barbers, $appointments, $workingSchedules, $today, $now)
            : [];
        $tomorrow = CarbonImmutable::parse($today, $timezone)->addDay()->toDateString();

        return [
            'mode' => $mode,
            'can_switch' => $canManageMembers && $personalBarber !== null,
            'date' => $today,
            'date_label' => ucfirst($now->locale('es')->isoFormat('dddd D [de] MMMM')),
            'now_label' => $now->format('H:i'),
            'greeting' => explode(' ', trim($user->name))[0] ?: $user->name,
            'permissions' => [
                'create' => $this->canCreateAppointments($membership, $user, $personalBarber)
                    && ! $this->containment->isSuspended($barbershop, 'appointments'),
            ],
            'metrics' => $metrics,
            'classification' => $this->classifyAppointments($appointments, $now, $timezone),
            'tomorrow_url' => $this->containment->isSuspended($barbershop, 'appointments')
                ? null
                : $this->agendaUrl($barbershop, $tomorrow, $mode === 'personal' && $canManageMembers ? $personalBarber?->id : null),
            'schedule' => $schedule,
            'appointments' => $appointmentRows,
            'next' => $next === null ? null : $this->appointmentRow(
                $next,
                $barbershop,
                $now,
                $mode === 'personal' && $canManageMembers ? $personalBarber?->id : null,
            ),
            'next_label' => $this->nextLabel($next, $now),
            'next_empty_title' => $emptyHero['title'] ?? null,
            'next_context' => $next === null ? $emptyHero['context'] : $this->nextContext($next, $now),
            'team' => $mode === 'business' ? $this->team($barbers, $workingSchedules, $businessHours, $appointments, $now) : [],
            'attention' => $attention,
            'links' => $links,
        ];
    }

    /** @return Collection<int, Appointment> */
    private function appointmentsFor(Barbershop $barbershop, string $date, string $mode, ?Barber $personalBarber): Collection
    {
        if ($mode === 'personal' && $personalBarber === null) {
            return new Collection;
        }

        return $barbershop->appointments()
            ->with(['barber:id,display_name', 'service:id,name', 'customer:id,name'])
            ->where('starts_at', '>=', $date.' 00:00:00')
            ->where('starts_at', '<', CarbonImmutable::parse($date, $barbershop->timezone)->addDay()->toDateString().' 00:00:00')
            ->when($mode === 'personal', fn ($query) => $query->where('barber_id', $personalBarber?->id))
            ->orderBy('starts_at')->orderBy('id')->get();
    }

    /** @param Collection<int, Barber> $barbers
     * @param  Collection<int, BusinessHour>  $businessHours
     * @return array<int, array{barber: Barber, start: ?int, end: ?int, configured: bool}>
     */
    private function workingSchedules(Collection $barbers, Collection $businessHours, CarbonImmutable $date): array
    {
        $weekday = $date->dayOfWeek;
        $businessHour = $businessHours->get($weekday);
        $businessStart = $businessHour !== null && ! $businessHour->closed && $businessHour->opens_at !== null
            ? $this->minutes($businessHour->opens_at) : null;
        $businessEnd = $businessHour !== null && ! $businessHour->closed && $businessHour->closes_at !== null
            ? $this->minutes($businessHour->closes_at) : null;
        $schedules = [];

        foreach ($barbers as $barber) {
            $availability = $barber->availabilities->firstWhere('weekday', $weekday);
            $configured = $availability !== null;
            $start = $businessStart;
            $end = $businessEnd;

            if ($availability === null || ! $availability->active || $businessStart === null || $businessEnd === null) {
                $start = $end = null;
            } else {
                $start = max($businessStart, $this->minutes($availability->starts_at));
                $end = min($businessEnd, $this->minutes($availability->ends_at));
                if ($start >= $end) {
                    $start = $end = null;
                }
            }

            $schedules[$barber->id] = ['barber' => $barber, 'start' => $start, 'end' => $end, 'configured' => $configured];
        }

        return $schedules;
    }

    /** @param Collection<int, Appointment> $appointments
     * @param  array<int, array{barber: Barber, start: ?int, end: ?int, configured: bool}>  $schedules
     * @param  Collection<int, Barber>  $barbers
     * @return array<string, int|float|null>
     */
    private function metrics(Collection $appointments, array $schedules, Collection $barbers, string $mode, string $date, string $timezone, CarbonImmutable $now): array
    {
        $completed = $appointments->where('status', Appointment::STATUS_COMPLETED)->count();
        $scheduled = $appointments->filter(fn (Appointment $appointment): bool => $appointment->status === Appointment::STATUS_SCHEDULED
            && CarbonImmutable::parse($appointment->getRawOriginal('ends_at'), $timezone)->greaterThan($now))->count();
        $availableMinutes = 0;
        $occupiedMinutes = 0;

        foreach ($schedules as $barberId => $schedule) {
            if ($schedule['start'] === null || $schedule['end'] === null) {
                continue;
            }
            $availableMinutes += $schedule['end'] - $schedule['start'];
            $busy = [];
            foreach ($appointments as $appointment) {
                if ($appointment->barber_id !== $barberId || ! in_array($appointment->status, [Appointment::STATUS_SCHEDULED, Appointment::STATUS_COMPLETED], true)) {
                    continue;
                }
                $start = $this->appointmentMinutes($appointment->getRawOriginal('starts_at'));
                $end = $this->appointmentMinutes($appointment->getRawOriginal('ends_at'));
                $start = max($schedule['start'], $start);
                $end = min($schedule['end'], $end);
                if ($start < $end) {
                    $busy[] = [$start, $end];
                }
            }
            $occupiedMinutes += $this->unionMinutes($busy);
        }

        $occupancy = $availableMinutes === 0 ? null : round($occupiedMinutes / $availableMinutes * 100, 1);
        $result = [
            'total' => $appointments->count(),
            'completed' => $completed,
            'remaining' => $scheduled,
            'occupancy' => $occupancy,
            'available_minutes' => $availableMinutes,
            'progress_total' => $appointments->where('status', Appointment::STATUS_SCHEDULED)->count() + $completed,
        ];
        if ($mode === 'business') {
            $result['working_barbers'] = count(array_filter($schedules, fn (array $schedule): bool => $schedule['start'] !== null));
        }

        return $result;
    }

    /** @param array<int, array{barber: Barber, start: ?int, end: ?int, configured: bool}> $schedules
     * @param  Collection<int, Appointment>  $appointments
     * @return array<string, mixed>
     */
    private function schedule(Barbershop $barbershop, ?Barber $personalBarber, array $schedules, Collection $businessHours, Collection $appointments, string $today, string $mode, CarbonImmutable $now, string $timezone): array
    {
        if ($mode === 'personal' && $personalBarber === null) {
            return ['label' => 'Horario sin configurar', 'state' => 'unconfigured', 'state_label' => 'Horario sin configurar', 'next_working_day' => null, 'next_working_date' => null, 'next_working_url' => null, 'next_gap' => null];
        }
        $selected = $mode === 'personal' ? ($schedules[$personalBarber?->id] ?? null) : null;
        $businessHour = $businessHours->get($now->dayOfWeek);
        if ($mode === 'business') {
            if ($businessHour === null || $businessHour->opens_at === null || $businessHour->closes_at === null) {
                $label = 'Horario del negocio sin configurar';
                $state = 'unconfigured';
                $stateLabel = 'Horario sin configurar';
            } elseif ($businessHour->closed) {
                $label = 'Negocio cerrado';
                $state = 'closed';
                $stateLabel = 'Día cerrado';
            } else {
                $nowMinutes = ((int) $now->format('H')) * 60 + (int) $now->format('i');
                $opensAt = $this->minutes($businessHour->opens_at);
                $closesAt = $this->minutes($businessHour->closes_at);
                $label = $this->time($opensAt).'–'.$this->time($closesAt);
                $state = $nowMinutes >= $opensAt && $nowMinutes < $closesAt ? 'open' : 'outside_hours';
                $stateLabel = $state === 'open' ? 'Abierto' : 'Fuera de horario';
            }
        } elseif ($selected === null || ! $selected['configured']) {
            $label = 'Horario sin configurar';
            $state = 'unconfigured';
            $stateLabel = 'Horario sin configurar';
        } elseif ($businessHour === null || $businessHour->opens_at === null || $businessHour->closes_at === null) {
            $label = 'Horario del negocio sin configurar';
            $state = 'business_unconfigured';
            $stateLabel = 'Horario del negocio sin configurar';
        } elseif ($businessHour->closed) {
            $label = 'Negocio cerrado';
            $state = 'closed';
            $stateLabel = 'Día cerrado';
        } elseif ($selected['start'] === null) {
            $label = 'Día libre';
            $state = 'off';
            $stateLabel = 'Día libre';
        } else {
            $label = $this->time($selected['start']).'–'.$this->time($selected['end']);
            $stateLabel = $this->barberState($selected, $businessHours, $appointments, $personalBarber->id, $now);
            $state = match ($stateLabel) {
                'Disponible' => 'available',
                'Cita en horario' => 'in_schedule',
                'Fuera de horario' => 'outside_hours',
                default => 'off',
            };
        }

        $nextWorkingDate = $mode === 'personal'
            ? $this->nextWorkingDate($personalBarber, $businessHours, $today, $timezone)
            : null;

        return [
            'label' => $label,
            'state' => $state,
            'state_label' => $stateLabel,
            'next_working_day' => $nextWorkingDate?->locale('es')->isoFormat('dddd D [de] MMMM'),
            'next_working_date' => $nextWorkingDate?->toDateString(),
            'next_working_url' => $nextWorkingDate !== null && ! $this->containment->isSuspended($barbershop, 'appointments')
                ? $this->agendaUrl($barbershop, $nextWorkingDate->toDateString(), $personalBarber?->id)
                : null,
            'next_gap' => $mode === 'personal' && $selected !== null
                ? $this->nextGap($selected, $appointments, $now)
                : null,
        ];
    }

    /** @param Collection<int, Barber> $barbers
     * @param  array<int, array{barber: Barber, start: ?int, end: ?int, configured: bool}>  $schedules
     * @param  Collection<int, Appointment>  $appointments
     * @return array<int, array{name: string, avatar: ?string, schedule: string, state_label: string}>
     */
    private function team(Collection $barbers, array $schedules, Collection $businessHours, Collection $appointments, CarbonImmutable $now): array
    {
        return $barbers->map(function (Barber $barber) use ($schedules, $businessHours, $appointments, $now): array {
            $schedule = $schedules[$barber->id];
            $state = $this->barberState($schedule, $businessHours, $appointments, $barber->id, $now);

            return [
                'name' => $barber->display_name,
                'avatar' => $barber->user?->avatar_url,
                'schedule' => $schedule['start'] === null ? '—' : $this->time($schedule['start']).'–'.$this->time($schedule['end']),
                'state_label' => $state,
            ];
        })->all();
    }

    /** @param array{barber: Barber, start: ?int, end: ?int, configured: bool} $schedule
     * @param  Collection<int, Appointment>  $appointments
     */
    private function barberState(array $schedule, Collection $businessHours, Collection $appointments, int $barberId, CarbonImmutable $now): string
    {
        if (! $schedule['configured']) {
            return 'Horario sin configurar';
        }
        $businessHour = $businessHours->get($now->dayOfWeek);
        if ($businessHour === null || $businessHour->opens_at === null || $businessHour->closes_at === null) {
            return 'Horario del negocio sin configurar';
        }
        if ($businessHour->closed) {
            return 'Día cerrado';
        }
        if ($schedule['start'] === null || $schedule['end'] === null) {
            return 'Día libre';
        }
        $nowMinutes = ((int) $now->format('H')) * 60 + (int) $now->format('i');
        foreach ($appointments as $appointment) {
            if ($appointment->barber_id === $barberId && $appointment->status === Appointment::STATUS_SCHEDULED) {
                $start = $this->appointmentMinutes($appointment->getRawOriginal('starts_at'));
                $end = $this->appointmentMinutes($appointment->getRawOriginal('ends_at'));
                if ($start <= $nowMinutes && $end > $nowMinutes) {
                    return 'Cita en horario';
                }
            }
        }

        return $nowMinutes >= $schedule['start'] && $nowMinutes < $schedule['end'] ? 'Disponible' : 'Fuera de horario';
    }

    /** @param Collection<int, Barber> $barbers
     * @param  Collection<int, Appointment>  $appointments
     * @param  array<int, array{barber: Barber, start: ?int, end: ?int, configured: bool}>  $schedules
     * @return array<int, array{label: string, url: string, kind: string, count: int}>
     */
    private function attention(Barbershop $barbershop, Collection $barbers, Collection $appointments, array $schedules, string $date, CarbonImmutable $now): array
    {
        $items = [];
        if (! $this->containment->isSuspended($barbershop, 'appointments')) {
            $staleAppointments = $appointments->filter(fn (Appointment $appointment): bool => $appointment->status === Appointment::STATUS_SCHEDULED
                && CarbonImmutable::parse($appointment->getRawOriginal('ends_at'), $barbershop->timezone)->lessThanOrEqualTo($now));
            $stale = $staleAppointments->first();
            if ($stale !== null) {
                $items[] = [
                    'label' => 'Hay una cita programada que ya terminó sin actualizarse.',
                    'url' => route('tenant.appointments.index', ['barbershop' => $barbershop, 'date' => $date, 'appointment' => $stale->id]),
                    'kind' => 'stale',
                    'count' => $staleAppointments->count(),
                ];
            }
            $cancelledCount = $appointments->where('status', Appointment::STATUS_CANCELLED)->count();
            if ($cancelledCount > 0) {
                $items[] = ['label' => 'Hay citas canceladas hoy.', 'url' => $this->agendaUrl($barbershop, $date), 'kind' => 'cancelled', 'count' => $cancelledCount];
            }
        }
        $missingSchedule = collect($schedules)->contains(fn (array $schedule): bool => ! $schedule['configured']);
        if ($barbers->isNotEmpty() && $missingSchedule && ! $this->containment->isSuspended($barbershop, 'barber-availability')) {
            $items[] = ['label' => 'Hay barberos sin horario configurado.', 'url' => route('tenant.barber-availability.index', $barbershop), 'kind' => 'availability', 'count' => count(array_filter($schedules, fn (array $schedule): bool => ! $schedule['configured']))];
        }

        return $items;
    }

    /** @return array<int, array{label: string, url: string}> */
    private function links(Barbershop $barbershop, string $mode, bool $canManageMembers, ?Barber $personalBarber, string $date): array
    {
        $links = [];
        if (! $this->containment->isSuspended($barbershop, 'appointments')) {
            $links[] = ['label' => 'Agenda', 'url' => $this->agendaUrl(
                $barbershop,
                $date,
                $mode === 'personal' && $canManageMembers ? $personalBarber?->id : null,
            )];
        }
        if ($mode === 'business' && $canManageMembers) {
            if (! $this->containment->isSuspended($barbershop, 'members')) {
                $links[] = ['label' => 'Equipo', 'url' => route('tenant.members.index', $barbershop)];
            }
            if (! $this->containment->isSuspended($barbershop, 'barber-availability')) {
                $links[] = ['label' => 'Disponibilidad', 'url' => route('tenant.barber-availability.index', $barbershop)];
            }
        } elseif ($mode === 'personal') {
            if (! $this->containment->isSuspended($barbershop, 'barbers') && $personalBarber !== null) {
                $links[] = ['label' => 'Mis servicios', 'url' => route('tenant.barber-services.self.edit', $barbershop)];
            }
            if ($personalBarber !== null) {
                $links[] = ['label' => 'Google Calendar', 'url' => route('tenant.google-calendar.show', $barbershop)];
            }
        }

        return $links;
    }

    private function nextWorkingDate(?Barber $barber, Collection $businessHours, string $today, string $timezone): ?CarbonImmutable
    {
        if ($barber === null) {
            return null;
        }
        for ($offset = 1; $offset <= 7; $offset++) {
            $date = CarbonImmutable::parse($today, $timezone)->addDays($offset);
            $businessHour = $businessHours->get($date->dayOfWeek);
            $availability = $barber->availabilities->firstWhere('weekday', $date->dayOfWeek);
            if ($businessHour !== null && ! $businessHour->closed && $businessHour->opens_at !== null
                && $businessHour->closes_at !== null && $availability !== null && $availability->active
                && max($this->minutes($businessHour->opens_at), $this->minutes($availability->starts_at))
                    < min($this->minutes($businessHour->closes_at), $this->minutes($availability->ends_at))) {
                return $date;
            }
        }

        return null;
    }

    /**
     * @param  array{barber: Barber, start: ?int, end: ?int, configured: bool}  $schedule
     * @param  Collection<int, Appointment>  $appointments
     */
    private function nextGap(array $schedule, Collection $appointments, CarbonImmutable $now): ?string
    {
        if ($schedule['start'] === null || $schedule['end'] === null) {
            return null;
        }
        $nowMinutes = ((int) $now->format('H')) * 60 + (int) $now->format('i') + ($now->second > 0 ? 1 : 0);
        $cursor = max($schedule['start'], $nowMinutes);
        $endOfAvailability = $schedule['end'];
        if ($cursor >= $endOfAvailability) {
            return null;
        }
        $busy = [];
        foreach ($appointments as $appointment) {
            if ($appointment->barber_id !== $schedule['barber']->id || $appointment->status !== Appointment::STATUS_SCHEDULED) {
                continue;
            }
            $start = max($schedule['start'], $this->appointmentMinutes($appointment->getRawOriginal('starts_at')));
            $end = min($endOfAvailability, $this->appointmentMinutes($appointment->getRawOriginal('ends_at')));
            if ($start < $end) {
                $busy[] = [$start, $end];
            }
        }
        usort($busy, fn (array $left, array $right): int => $left[0] <=> $right[0]);
        foreach ($busy as [$start, $end]) {
            if ($end <= $cursor) {
                continue;
            }
            if ($start > $cursor) {
                return $this->time($cursor).'–'.$this->time($start);
            }
            $cursor = max($cursor, $end);
        }

        return $cursor < $endOfAvailability
            ? $this->time($cursor).'–'.$this->time($endOfAvailability)
            : null;
    }

    /** @param Collection<int, Appointment> $appointments
     * @return array{upcoming: int, current: int, stale: int, completed: int, cancelled: int, no_show: int}
     */
    private function classifyAppointments(Collection $appointments, CarbonImmutable $now, string $timezone): array
    {
        $classification = [
            'upcoming' => 0,
            'current' => 0,
            'stale' => 0,
            'completed' => 0,
            'cancelled' => 0,
            'no_show' => 0,
        ];

        foreach ($appointments as $appointment) {
            if ($appointment->status === Appointment::STATUS_COMPLETED) {
                $classification['completed']++;

                continue;
            }
            if ($appointment->status === Appointment::STATUS_CANCELLED) {
                $classification['cancelled']++;

                continue;
            }
            if ($appointment->status === Appointment::STATUS_NO_SHOW) {
                $classification['no_show']++;

                continue;
            }

            $startsAt = CarbonImmutable::parse($appointment->getRawOriginal('starts_at'), $timezone);
            $endsAt = CarbonImmutable::parse($appointment->getRawOriginal('ends_at'), $timezone);
            if ($startsAt->greaterThan($now)) {
                $classification['upcoming']++;
            } elseif ($endsAt->greaterThan($now)) {
                $classification['current']++;
            } else {
                $classification['stale']++;
            }
        }

        return $classification;
    }

    /** @param Collection<int, Appointment> $appointments */
    private function nextAppointment(Collection $appointments, CarbonImmutable $now): ?Appointment
    {
        return $appointments->first(fn (Appointment $appointment): bool => $appointment->status === Appointment::STATUS_SCHEDULED
            && CarbonImmutable::parse($appointment->getRawOriginal('ends_at'), $now->timezone)->greaterThan($now));
    }

    private function appointmentRow(Appointment $appointment, Barbershop $barbershop, CarbonImmutable $now, ?int $barberFilterId = null): array
    {
        $startsAt = CarbonImmutable::parse($appointment->getRawOriginal('starts_at'), $barbershop->timezone);
        $endsAt = CarbonImmutable::parse($appointment->getRawOriginal('ends_at'), $barbershop->timezone);
        $statusLabel = match ($appointment->status) {
            Appointment::STATUS_SCHEDULED => 'Programada',
            Appointment::STATUS_COMPLETED => 'Completada',
            Appointment::STATUS_CANCELLED => 'Cancelada',
            Appointment::STATUS_NO_SHOW => 'No asistió',
            default => $appointment->status,
        };
        $canComplete = $appointment->status === Appointment::STATUS_SCHEDULED
            && $startsAt->lessThanOrEqualTo($now)
            && ! $this->containment->isSuspended($barbershop, 'appointments');

        return [
            'id' => $appointment->id,
            'customer' => $appointment->customer?->name ?? 'Cliente sin registrar',
            'service' => $appointment->service?->name ?? 'Servicio',
            'barber' => $appointment->barber?->display_name ?? 'Barbero',
            'start' => $startsAt->format('H:i'),
            'end' => $endsAt->format('H:i'),
            'duration' => (int) $startsAt->diffInMinutes($endsAt),
            'price' => $appointment->price === null ? null : '$'.number_format((float) $appointment->price, 2, '.', ','),
            'status' => $appointment->status,
            'status_label' => $statusLabel,
            'url' => route('tenant.appointments.index', array_filter([
                'barbershop' => $barbershop,
                'date' => $startsAt->toDateString(),
                'appointment' => $appointment->id,
                'barber_id' => $barberFilterId,
            ], fn (mixed $value): bool => $value !== null)),
            'can_complete' => $canComplete,
            'complete_url' => $canComplete ? route('tenant.appointments.complete', [$barbershop, $appointment]) : null,
        ];
    }

    /** @param array<string, mixed> $schedule
     * @param  Collection<int, Appointment>  $appointments
     * @return array{title: string, context: string}
     */
    private function emptyHero(?Barber $personalBarber, array $schedule, Collection $appointments, string $mode, CarbonImmutable $now): array
    {
        if ($mode !== 'personal') {
            return ['title' => 'Sin próximas citas', 'context' => 'No hay citas programadas pendientes hoy.'];
        }
        if ($personalBarber === null) {
            return ['title' => 'Horario sin configurar', 'context' => 'No hay un horario de trabajo configurado para hoy.'];
        }
        $staleAppointment = $appointments->first(fn (Appointment $appointment): bool => $appointment->status === Appointment::STATUS_SCHEDULED
            && CarbonImmutable::parse($appointment->getRawOriginal('ends_at'), $now->timezone)->lessThanOrEqualTo($now));
        if ($staleAppointment !== null) {
            return ['title' => 'Cita pendiente de actualizar', 'context' => 'Hay una cita programada que ya terminó sin actualizarse.'];
        }
        if (in_array($schedule['state'], ['unconfigured', 'business_unconfigured'], true)) {
            return ['title' => 'Horario sin configurar', 'context' => 'No hay un horario de trabajo configurado para hoy.'];
        }
        if ($schedule['state'] === 'closed') {
            return ['title' => 'Día cerrado', 'context' => 'La barbería está cerrada hoy.'];
        }
        if ($schedule['state'] === 'off') {
            $nextWorkingDay = $schedule['next_working_day'];

            return [
                'title' => 'Día libre',
                'context' => $nextWorkingDay === null
                    ? 'No hay otra jornada configurada esta semana.'
                    : 'Tu próxima jornada es '.$nextWorkingDay.'.',
            ];
        }
        [$startsAt, $endsAt] = explode('–', $schedule['label']);
        $nowMinutes = ((int) $now->format('H')) * 60 + (int) $now->format('i');
        if ($nowMinutes < $this->minutes($startsAt)) {
            return ['title' => 'Jornada por comenzar', 'context' => 'Tu horario comienza a las '.$startsAt.'.'];
        }
        if ($nowMinutes >= $this->minutes($endsAt)) {
            $completed = $appointments->where('status', Appointment::STATUS_COMPLETED)->count();

            return [
                'title' => 'Jornada finalizada',
                'context' => $completed > 0
                    ? 'Hoy completaste '.$completed.' '.($completed === 1 ? 'cita' : 'citas').'.'
                    : 'Tu horario de hoy terminó a las '.$endsAt.'.',
            ];
        }

        return [
            'title' => 'Disponibilidad restante',
            'context' => $schedule['next_gap'] === null
                ? 'Tu horario sigue activo hasta las '.$endsAt.'.'
                : 'Siguiente intervalo libre: '.$schedule['next_gap'].'.',
        ];
    }

    private function nextLabel(?Appointment $appointment, CarbonImmutable $now): string
    {
        if ($appointment === null) {
            return 'Sin citas pendientes';
        }
        $startsAt = CarbonImmutable::parse($appointment->getRawOriginal('starts_at'), $now->timezone);

        return $startsAt->lessThanOrEqualTo($now) ? 'Cita en horario' : 'Próxima cita';
    }

    private function nextContext(?Appointment $appointment, CarbonImmutable $now): string
    {
        $startsAt = CarbonImmutable::parse($appointment->getRawOriginal('starts_at'), $now->timezone);
        if ($startsAt->lessThanOrEqualTo($now)) {
            return 'La cita está dentro de su horario programado.';
        }
        $minutes = (int) $now->diffInMinutes($startsAt);

        return 'Comienza en '.$minutes.' '.($minutes === 1 ? 'minuto' : 'minutos').'.';
    }

    private function agendaUrl(Barbershop $barbershop, string $date, ?int $barberId = null): string
    {
        return route('tenant.appointments.index', array_filter([
            'barbershop' => $barbershop,
            'date' => $date,
            'barber_id' => $barberId,
        ], fn (mixed $value): bool => $value !== null));
    }

    private function minutes(string $time): int
    {
        return ((int) substr($time, 0, 2)) * 60 + (int) substr($time, 3, 2);
    }

    private function appointmentMinutes(string $datetime): int
    {
        return $this->minutes(substr($datetime, 11, 5));
    }

    /** @param array<int, array{0: int, 1: int}> $windows */
    private function unionMinutes(array $windows): int
    {
        if ($windows === []) {
            return 0;
        }
        usort($windows, fn (array $left, array $right): int => $left[0] <=> $right[0]);
        $total = 0;
        [$start, $end] = array_shift($windows);
        foreach ($windows as [$nextStart, $nextEnd]) {
            if ($nextStart <= $end) {
                $end = max($end, $nextEnd);
            } else {
                $total += $end - $start;
                [$start, $end] = [$nextStart, $nextEnd];
            }
        }

        return $total + $end - $start;
    }

    private function time(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    private function canCreateAppointments(?Membership $membership, User $user, ?Barber $personalBarber): bool
    {
        return $user->is_platform_admin
            || $membership?->canManageTenant() === true
            || ($membership?->canWorkAsBarber() === true && $personalBarber !== null);
    }
}
