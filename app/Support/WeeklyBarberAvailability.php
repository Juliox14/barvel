<?php

namespace App\Support;

use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Barbershop;
use App\Models\BusinessHour;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class WeeklyBarberAvailability
{
    /** @return array<string, mixed> */
    public function matrix(Barbershop $barbershop, ?Barber $personalBarber = null): array
    {
        $this->assertPersonalBarber($barbershop, $personalBarber);
        $days = $barbershop->businessHours()->where('closed', false)
            ->whereNotNull('opens_at')->whereNotNull('closes_at')->get()
            ->sortBy(fn (BusinessHour $day): int => ($day->weekday + 6) % 7)->values();
        $barbers = $barbershop->barbers()->where('active', true)
            ->when($personalBarber !== null, fn ($query) => $query->whereKey($personalBarber->id))
            ->with('availabilities')->orderBy('id')->get();

        return [
            'version' => $this->version($barbers, $days),
            'days' => $days->map(fn (BusinessHour $day): array => [
                'weekday' => $day->weekday,
                'label' => BusinessHour::weekdayLabels()[$day->weekday],
                'opens_at' => substr($day->opens_at, 0, 5),
                'closes_at' => substr($day->closes_at, 0, 5),
            ])->all(),
            'barbers' => $barbers->sortBy('display_name')->values()->map(fn (Barber $barber): array => [
                'id' => $barber->id,
                'name' => $barber->display_name,
                'initials' => mb_strtoupper(mb_substr($barber->display_name, 0, 1)),
                'days' => $days->map(function (BusinessHour $day) use ($barber): array {
                    $record = $barber->availabilities->firstWhere('weekday', $day->weekday);

                    return [
                        'barber_id' => $barber->id,
                        'weekday' => $day->weekday,
                        'status' => $record === null ? 'pending' : ($record->active ? 'available' : 'off'),
                        'starts_at' => $record ? substr($record->starts_at, 0, 5) : '',
                        'ends_at' => $record ? substr($record->ends_at, 0, 5) : '',
                    ];
                })->all(),
            ])->all(),
        ];
    }

    /** @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function save(Barbershop $barbershop, array $input, ?Barber $personalBarber = null): array
    {
        $this->assertPersonalBarber($barbershop, $personalBarber);
        $validated = Validator::make($input, [
            'version' => ['required', 'string', 'size:64'],
            'confirmation' => ['nullable', 'string', 'size:64'],
            'rows' => ['required', 'array', 'min:1'],
            'rows.*' => ['required', 'array:barber_id,weekday,status,starts_at,ends_at'],
            'rows.*.barber_id' => ['required', 'integer'],
            'rows.*.weekday' => ['required', 'integer', 'between:0,6'],
            'rows.*.status' => ['required', 'in:available,off'],
            'rows.*.starts_at' => ['nullable', 'date_format:H:i'],
            'rows.*.ends_at' => ['nullable', 'date_format:H:i'],
        ])->validate();

        return DB::transaction(function () use ($barbershop, $validated, $personalBarber): array {
            $barbers = $barbershop->barbers()->where('active', true)
                ->when($personalBarber !== null, fn ($query) => $query->whereKey($personalBarber->id))
                ->orderBy('id')->lockForUpdate()->get();
            if ($personalBarber !== null && ! $barbers->contains('id', $personalBarber->id)) {
                abort(404);
            }
            $days = $barbershop->businessHours()->where('closed', false)
                ->whereNotNull('opens_at')->whereNotNull('closes_at')->orderBy('weekday')->lockForUpdate()->get();
            $barbers->load('availabilities');
            if (! hash_equals($this->version($barbers, $days), $validated['version'])) {
                return ['stale' => true, 'message' => 'La semana cambió en otra sesión. Recarga la página antes de guardar.'];
            }
            $rows = collect($validated['rows'])->keyBy(fn (array $row): string => $row['barber_id'].':'.$row['weekday']);
            $expected = $barbers->flatMap(fn (Barber $barber) => $days->map(fn (BusinessHour $day): string => $barber->id.':'.$day->weekday));
            if ($expected->isEmpty() || $rows->count() !== count($validated['rows']) || $expected->count() !== $rows->count() || $expected->diff($rows->keys())->isNotEmpty()) {
                throw ValidationException::withMessages(['rows' => 'Configura todos los días abiertos de cada barbero activo, sin repetir días.']);
            }
            foreach ($rows as $row) {
                if ($row['status'] === 'available') {
                    $day = $days->firstWhere('weekday', (int) $row['weekday']);
                    $start = $row['starts_at'] ?? '';
                    $end = $row['ends_at'] ?? '';
                    if ($start === '' || $end === '' || $start >= $end || $start < substr($day->opens_at, 0, 5) || $end > substr($day->closes_at, 0, 5)) {
                        throw ValidationException::withMessages(['rows' => 'Cada horario debe tener entrada y salida válidas dentro del horario de apertura.']);
                    }
                }
            }
            $changed = $rows->filter(function (array $row) use ($barbers): bool {
                $record = $barbers->firstWhere('id', (int) $row['barber_id'])->availabilities->firstWhere('weekday', (int) $row['weekday']);

                return $record === null || $record->active !== ($row['status'] === 'available')
                    || ($row['status'] === 'available' && (substr($record->starts_at, 0, 5) !== $row['starts_at'] || substr($record->ends_at, 0, 5) !== $row['ends_at']));
            });
            $conflicts = $this->conflicts($barbershop, $changed);
            $confirmation = hash_hmac('sha256', json_encode([$barbershop->id, $validated['version'], $rows->sortKeys()->all(), $conflicts]), config('app.key'));
            if ($conflicts !== [] && ! hash_equals($confirmation, $validated['confirmation'] ?? '')) {
                return ['message' => 'Hay citas que quedan fuera del nuevo horario. No se cancelará ninguna cita.', 'conflicts' => $conflicts, 'confirmation' => $confirmation];
            }
            foreach ($changed as $row) {
                $barber = $barbers->firstWhere('id', (int) $row['barber_id']);
                $day = $days->firstWhere('weekday', (int) $row['weekday']);
                $record = $barber->availabilities->firstWhere('weekday', (int) $row['weekday']);
                $barber->availabilities()->updateOrCreate(['weekday' => $row['weekday']], [
                    'active' => $row['status'] === 'available',
                    'starts_at' => $row['status'] === 'available' ? $row['starts_at'] : ($record?->starts_at ?? $day->opens_at),
                    'ends_at' => $row['status'] === 'available' ? $row['ends_at'] : ($record?->ends_at ?? $day->closes_at),
                ]);
            }

            return ['message' => 'Horarios semanales guardados.', 'weekly' => $this->matrix($barbershop, $personalBarber)];
        });
    }

    /** @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function savePartial(Barbershop $barbershop, array $input, ?Barber $personalBarber = null): array
    {
        $this->assertPersonalBarber($barbershop, $personalBarber);
        $validated = Validator::make($input, [
            'version' => ['required', 'string', 'size:64'],
            'confirmation' => ['nullable', 'string', 'size:64'],
            'rows' => ['required', 'array', 'min:1'],
            'rows.*' => ['required', 'array:barber_id,weekday,status,starts_at,ends_at'],
            'rows.*.barber_id' => ['required', 'integer'],
            'rows.*.weekday' => ['required', 'integer', 'between:0,6'],
            'rows.*.status' => ['required', 'in:available,off'],
            'rows.*.starts_at' => ['nullable', 'date_format:H:i'],
            'rows.*.ends_at' => ['nullable', 'date_format:H:i'],
        ])->validate();

        return DB::transaction(function () use ($barbershop, $validated, $personalBarber): array {
            $barbers = $barbershop->barbers()->where('active', true)
                ->when($personalBarber !== null, fn ($query) => $query->whereKey($personalBarber->id))
                ->orderBy('id')->lockForUpdate()->get();
            if ($personalBarber !== null && ! $barbers->contains('id', $personalBarber->id)) {
                abort(404);
            }
            $days = $barbershop->businessHours()->where('closed', false)
                ->whereNotNull('opens_at')->whereNotNull('closes_at')->orderBy('weekday')->lockForUpdate()->get();
            $barbers->load('availabilities');

            if (! hash_equals($this->version($barbers, $days), $validated['version'])) {
                return ['stale' => true, 'message' => 'La semana cambió en otra sesión. Recarga la página antes de guardar.'];
            }

            $rows = collect($validated['rows'])->keyBy(fn (array $row): string => $row['barber_id'].':'.$row['weekday']);
            $submittedRows = count($validated['rows']);
            $expected = $barbers->flatMap(fn (Barber $barber) => $days->map(fn (BusinessHour $day): string => $barber->id.':'.$day->weekday));

            if ($rows->count() !== $submittedRows || $expected->isEmpty() || $rows->keys()->diff($expected)->isNotEmpty()) {
                throw ValidationException::withMessages(['rows' => 'Selecciona días abiertos de barberos activos de esta barbería, sin repetir días.']);
            }

            foreach ($rows as $row) {
                if ($row['status'] === 'available') {
                    $day = $days->firstWhere('weekday', (int) $row['weekday']);
                    $start = $row['starts_at'] ?? '';
                    $end = $row['ends_at'] ?? '';

                    if ($day === null || $start === '' || $end === '' || $start >= $end
                        || $start < substr($day->opens_at, 0, 5) || $end > substr($day->closes_at, 0, 5)) {
                        throw ValidationException::withMessages(['rows' => 'Cada horario debe tener entrada y salida válidas dentro del horario de apertura.']);
                    }
                }
            }

            $changed = $rows->filter(function (array $row) use ($barbers): bool {
                $record = $barbers->firstWhere('id', (int) $row['barber_id'])->availabilities->firstWhere('weekday', (int) $row['weekday']);

                return $record === null || $record->active !== ($row['status'] === 'available')
                    || ($row['status'] === 'available' && (substr($record->starts_at, 0, 5) !== $row['starts_at'] || substr($record->ends_at, 0, 5) !== $row['ends_at']));
            });
            $conflicts = $this->conflicts($barbershop, $changed);
            $confirmation = hash_hmac('sha256', json_encode([$barbershop->id, $validated['version'], $rows->sortKeys()->all(), $conflicts]), config('app.key'));

            if ($conflicts !== [] && ! hash_equals($confirmation, $validated['confirmation'] ?? '')) {
                return ['message' => 'Hay citas que quedan fuera del nuevo horario. No se cancelará ninguna cita.', 'conflicts' => $conflicts, 'confirmation' => $confirmation];
            }

            foreach ($changed as $row) {
                $barber = $barbers->firstWhere('id', (int) $row['barber_id']);
                $day = $days->firstWhere('weekday', (int) $row['weekday']);
                $record = $barber->availabilities->firstWhere('weekday', (int) $row['weekday']);
                $barber->availabilities()->updateOrCreate(['weekday' => $row['weekday']], [
                    'active' => $row['status'] === 'available',
                    'starts_at' => $row['status'] === 'available' ? $row['starts_at'] : ($record?->starts_at ?? $day->opens_at),
                    'ends_at' => $row['status'] === 'available' ? $row['ends_at'] : ($record?->ends_at ?? $day->closes_at),
                ]);
            }

            return ['message' => 'Horarios semanales guardados.', 'weekly' => $this->matrix($barbershop, $personalBarber)];
        });
    }

    private function assertPersonalBarber(Barbershop $barbershop, ?Barber $barber): void
    {
        if ($barber !== null) {
            abort_unless($barber->barbershop_id === $barbershop->id && $barber->active, 404);
        }
    }

    /** @param Collection<int, Barber> $barbers
     * @param  Collection<int, BusinessHour>  $days
     */
    private function version(Collection $barbers, Collection $days): string
    {
        return hash('sha256', json_encode([
            $days->sortBy('weekday')->map(fn (BusinessHour $day): array => [$day->weekday, $day->opens_at, $day->closes_at])->values()->all(),
            $barbers->sortBy('id')->map(fn (Barber $barber): array => [$barber->id, $barber->availabilities->sortBy('weekday')->map(fn ($record): array => [$record->weekday, $record->starts_at, $record->ends_at, $record->active])->values()->all()])->values()->all(),
        ]));
    }

    /** @param Collection<string, array<string, mixed>> $changed
     * @return array<int, array<string, mixed>>
     */
    private function conflicts(Barbershop $barbershop, Collection $changed): array
    {
        if ($changed->isEmpty()) {
            return [];
        }

        return $barbershop->appointments()->whereIn('barber_id', $changed->pluck('barber_id')->unique())
            ->where('status', Appointment::STATUS_SCHEDULED)
            ->where('ends_at', '>', now($barbershop->timezone)->format('Y-m-d H:i:s'))
            ->with(['barber', 'customer'])->orderBy('starts_at')->orderBy('id')->get()
            ->filter(function (Appointment $appointment) use ($changed): bool {
                $row = $changed->get($appointment->barber_id.':'.$appointment->starts_at->dayOfWeek);

                return $row !== null && ($row['status'] === 'off'
                    || $appointment->starts_at->toDateString() !== $appointment->ends_at->toDateString()
                    || $appointment->starts_at->format('H:i') < $row['starts_at']
                    || $appointment->ends_at->format('H:i') > $row['ends_at']);
            })->map(fn (Appointment $appointment): array => [
                'id' => $appointment->id,
                'barber' => $appointment->barber->display_name,
                'customer' => $appointment->customer?->name ?? 'Sin cliente',
                'date' => $appointment->starts_at->format('d/m/Y'),
                'starts_at' => $appointment->starts_at->format('H:i'),
                'ends_at' => $appointment->ends_at->format('H:i'),
            ])->values()->all();
    }
}
