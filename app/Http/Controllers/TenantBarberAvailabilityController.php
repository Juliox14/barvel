<?php

namespace App\Http\Controllers;

use App\Models\Barber;
use App\Models\BarberAvailability;
use App\Models\Barbershop;
use App\Models\BusinessHour;
use App\Models\Membership;
use App\Models\User;
use App\Support\TableSort;
use App\Support\TenantDashboard;
use App\Support\WeeklyBarberAvailability;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class TenantBarberAvailabilityController extends Controller
{
    public function index(Request $request, Barbershop $barbershop): View
    {
        return $this->availabilityView($request, $barbershop, false);
    }

    public function personalIndex(Request $request, Barbershop $barbershop): View
    {
        return $this->availabilityView($request, $barbershop, true);
    }

    private function availabilityView(Request $request, Barbershop $barbershop, bool $personal): View
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $personalBarber = $personal ? $this->personalBarber($request, $barbershop) : null;

        if (! $personal) {
            $this->authorizeManagement($barbershop);
        }

        $availabilitySortColumns = [
            'weekday' => 'barber_availabilities.weekday',
            'starts_at' => 'barber_availabilities.starts_at',
            'ends_at' => 'barber_availabilities.ends_at',
            'status' => static function ($query, string $direction): void {
                $query->orderByRaw("CASE WHEN barber_availabilities.active = 1 THEN 'Activa' ELSE 'Inactiva' END {$direction}");
            },
        ];
        $sortState = TableSort::state($request, $availabilitySortColumns, 'weekday');
        $barbers = $personal
            ? new Collection([$personalBarber->load(['user', 'availabilities'])])
            : $barbershop->barbers()
                ->with(['user', 'availabilities' => function ($query) use ($availabilitySortColumns, $sortState): void {
                    if ($sortState['requested']) {
                        TableSort::apply($query->getQuery(), $availabilitySortColumns, $sortState['sort'], $sortState['direction']);
                    } else {
                        $query->orderBy('weekday')->orderBy('barber_availabilities.id');
                    }
                }])
                ->join('users', 'users.id', '=', 'barbers.user_id')
                ->orderBy('barbers.active', 'desc')
                ->orderBy('barbers.display_name')
                ->select('barbers.*')
                ->get();
        $openBusinessHours = $barbershop->businessHours()->where('closed', false)->orderBy('weekday')->get();

        return view('tenant.barber-availability-index', [
            'barbershop' => $barbershop,
            'weekly' => app(WeeklyBarberAvailability::class)->matrix($barbershop, $personalBarber),
            'barbers' => $barbers,
            'sortState' => $sortState,
            'activeBarbers' => $personal ? $barbers : $barbers->where('active', true)->values(),
            'openBusinessHours' => $openBusinessHours,
            'weekdayLabels' => BusinessHour::weekdayLabels(),
            'roleLabel' => TenantDashboard::roleLabel(TenantDashboard::membershipFor($user, $barbershop)),
            'canManageMembers' => ! $personal,
            'personalSpace' => $personal,
            'personalBarber' => $personalBarber,
            'personalRoutes' => $personal ? $this->personalAvailabilityRoutes($barbershop) : [],
        ]);
    }

    public function personalWeek(Request $request, Barbershop $barbershop, WeeklyBarberAvailability $availability): JsonResponse
    {
        $barber = $this->personalBarber($request, $barbershop);
        $result = $availability->save($barbershop, $request->all(), $barber);

        return response()->json($result, isset($result['stale']) || isset($result['conflicts']) ? 409 : 200);
    }

    public function week(Request $request, Barbershop $barbershop, WeeklyBarberAvailability $availability): JsonResponse
    {
        $this->authorizeManagement($barbershop);
        $result = $availability->save($barbershop, $request->all());

        return response()->json($result, isset($result['stale']) || isset($result['conflicts']) ? 409 : 200);
    }

    public function personalPartial(Request $request, Barbershop $barbershop, WeeklyBarberAvailability $availability): JsonResponse
    {
        $barber = $this->personalBarber($request, $barbershop);
        $result = $availability->savePartial($barbershop, $request->all(), $barber);

        return response()->json($result, isset($result['stale']) || isset($result['conflicts']) ? 409 : 200);
    }

    public function partial(Request $request, Barbershop $barbershop, WeeklyBarberAvailability $availability): JsonResponse
    {
        $this->authorizeManagement($barbershop);
        $result = $availability->savePartial($barbershop, $request->all());

        return response()->json($result, isset($result['stale']) || isset($result['conflicts']) ? 409 : 200);
    }

    public function personalStore(Request $request, Barbershop $barbershop): RedirectResponse
    {
        return $this->store($request, $barbershop, true);
    }

    public function store(Request $request, Barbershop $barbershop, bool $personal = false): RedirectResponse
    {
        $personalBarber = $personal ? $this->personalBarber($request, $barbershop) : null;

        if (! $personal) {
            $this->authorizeManagement($barbershop);
        }

        $validated = $request->validate($this->rules($barbershop, personal: $personal, barber: $personalBarber));
        $barber = $personalBarber ?? $this->validatedActiveBarber($barbershop, (int) $validated['barber_id']);
        $this->validateBusinessHourBounds($barbershop, (int) $validated['weekday'], $validated['starts_at'], $validated['ends_at']);

        $barber->availabilities()->create([
            'weekday' => $validated['weekday'],
            'starts_at' => $validated['starts_at'],
            'ends_at' => $validated['ends_at'],
            'active' => (bool) ($validated['active'] ?? true),
        ]);

        return redirect()
            ->route($personal ? 'tenant.personal.availability.index' : 'tenant.barber-availability.index', $barbershop)
            ->with('status', 'Disponibilidad creada correctamente.');
    }

    public function personalUpdate(Request $request, Barbershop $barbershop, BarberAvailability $barberAvailability): RedirectResponse
    {
        return $this->update($request, $barbershop, $barberAvailability, true);
    }

    public function update(Request $request, Barbershop $barbershop, BarberAvailability $barberAvailability, bool $personal = false): RedirectResponse
    {
        $barberAvailability->load('barber');

        abort_unless($barberAvailability->barber->barbershop_id === $barbershop->id, 404);
        $personalBarber = $personal ? $this->personalBarber($request, $barbershop) : null;
        if ($personal) {
            abort_unless($barberAvailability->barber_id === $personalBarber->id, 404);
        } else {
            $this->authorizeManagement($barbershop);
        }

        $validated = $request->validate($this->rules($barbershop, $barberAvailability, $personal));
        $this->validateBusinessHourBounds($barbershop, (int) $validated['weekday'], $validated['starts_at'], $validated['ends_at']);

        $barberAvailability->update([
            'weekday' => $validated['weekday'],
            'starts_at' => $validated['starts_at'],
            'ends_at' => $validated['ends_at'],
            'active' => (bool) $validated['active'],
        ]);

        return redirect()
            ->route($personal ? 'tenant.personal.availability.index' : 'tenant.barber-availability.index', $barbershop)
            ->with('status', 'Disponibilidad actualizada correctamente.');
    }

    private function authorizeManagement(Barbershop $barbershop): void
    {
        $user = request()->user();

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

    /**
     * @return array<string, array<int, mixed>>
     */
    private function rules(Barbershop $barbershop, ?BarberAvailability $barberAvailability = null, bool $personal = false, ?Barber $barber = null): array
    {
        $barberId = $barberAvailability?->barber_id ?? ($personal ? $barber?->id : request()->integer('barber_id'));

        return [
            'barber_id' => $personal
                ? ['prohibited']
                : ($barberAvailability === null
                    ? ['required', 'integer', Rule::exists(Barber::class, 'id')]
                    : ['missing']),
            'weekday' => [
                'required',
                'integer',
                'min:'.BusinessHour::WEEKDAY_SUNDAY,
                'max:'.BusinessHour::WEEKDAY_SATURDAY,
                Rule::unique(BarberAvailability::class, 'weekday')
                    ->where(fn ($query) => $query->where('barber_id', $barberId))
                    ->ignore($barberAvailability),
            ],
            'starts_at' => ['required', 'date_format:H:i', 'before:ends_at'],
            'ends_at' => ['required', 'date_format:H:i'],
            'active' => [$barberAvailability === null ? 'sometimes' : 'required', 'boolean'],
        ];
    }

    private function personalBarber(Request $request, Barbershop $barbershop): Barber
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $membership = Membership::query()
            ->forTenantRole($barbershop, Membership::ROLE_BARBER)
            ->where('user_id', $user->id)
            ->first();
        abort_unless($membership !== null, 403);

        return $barbershop->barbers()->where('user_id', $user->id)->where('active', true)->firstOrFail();
    }

    /** @return array<string, string> */
    private function personalAvailabilityRoutes(Barbershop $barbershop): array
    {
        return [
            'index' => route('tenant.personal.availability.index', $barbershop, false),
            'store' => route('tenant.personal.availability.store', $barbershop, false),
            'week' => route('tenant.personal.availability.week', $barbershop, false),
            'partial' => route('tenant.personal.availability.partial', $barbershop, false),
            'update' => route('tenant.personal.availability.update', [$barbershop, '__availability__'], false),
        ];
    }

    private function validatedActiveBarber(Barbershop $barbershop, int $barberId): Barber
    {
        $barber = Barber::query()
            ->whereKey($barberId)
            ->where('barbershop_id', $barbershop->id)
            ->where('active', true)
            ->first();

        if ($barber === null) {
            throw ValidationException::withMessages([
                'barber_id' => 'Selecciona un barbero activo de esta barbería.',
            ]);
        }

        return $barber;
    }

    private function validateBusinessHourBounds(Barbershop $barbershop, int $weekday, string $startsAt, string $endsAt): void
    {
        $businessHour = $barbershop->businessHours()
            ->where('weekday', $weekday)
            ->where('closed', false)
            ->first();

        if ($businessHour === null || $businessHour->opens_at === null || $businessHour->closes_at === null) {
            throw ValidationException::withMessages([
                'weekday' => 'El día seleccionado debe tener un horario de negocio abierto.',
            ]);
        }

        $opensAt = mb_substr((string) $businessHour->opens_at, 0, 5);
        $closesAt = mb_substr((string) $businessHour->closes_at, 0, 5);

        if ($startsAt < $opensAt || $endsAt > $closesAt) {
            throw ValidationException::withMessages([
                'starts_at' => 'La disponibilidad debe estar dentro del horario de negocio del día seleccionado.',
            ]);
        }
    }
}
