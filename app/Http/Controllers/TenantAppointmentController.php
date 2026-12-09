<?php

namespace App\Http\Controllers;

use App\Http\Requests\AppointmentRestorationRequest;
use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Barbershop;
use App\Models\Customer;
use App\Models\Membership;
use App\Models\Service;
use App\Models\User;
use App\Support\AppointmentHistory;
use App\Support\AppointmentPushDispatcher;
use App\Support\AppointmentRestoration;
use App\Support\AppointmentScheduler;
use App\Support\SecurityAuditLogger;
use App\Support\TableSort;
use App\Support\TenantAgenda;
use App\Support\TenantDashboard;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class TenantAppointmentController extends Controller
{
    public function personalIndex(Request $request, Barbershop $barbershop, TenantAgenda $tenantAgenda): View|JsonResponse
    {
        return $this->index($request, $barbershop, $tenantAgenda, true);
    }

    public function index(Request $request, Barbershop $barbershop, TenantAgenda $tenantAgenda, bool $personal = false): View|JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $membership = TenantDashboard::membershipFor($user, $barbershop);
        $isPlatformAdmin = $user->is_platform_admin;
        abort_unless($membership !== null || $isPlatformAdmin, 403);

        $barber = $personal ? $this->personalBarber($request, $barbershop) : null;
        $canManageAppointments = ! $personal && ($isPlatformAdmin || $membership?->canManageTenant() === true);
        $canCreateAppointments = $personal || $canManageAppointments || $membership?->canWorkAsBarber() === true;

        if (! $personal && ! $canManageAppointments) {
            abort_unless($membership?->canWorkAsBarber() === true, 403);
            $barber = $barbershop->barbers()
                ->where('user_id', $user->id)
                ->where('active', true)
                ->with(['user', 'availabilities'])
                ->firstOrFail();
        }

        $validated = $request->validate([
            'date' => ['sometimes', 'date_format:Y-m-d'],
            'view' => ['sometimes', Rule::in(['day', 'week', 'list'])],
            'barber_id' => ['sometimes', 'nullable', 'integer'],
            'service_id' => ['sometimes', 'nullable', 'integer'],
            'status' => ['sometimes', 'nullable', Rule::in([
                Appointment::STATUS_SCHEDULED,
                Appointment::STATUS_COMPLETED,
                Appointment::STATUS_CANCELLED,
                Appointment::STATUS_NO_SHOW,
            ])],
        ]);
        $date = $validated['date'] ?? now($barbershop->timezone)->toDateString();
        $view = $validated['view'] ?? 'day';
        $barberId = $personal ? $barber?->id : (isset($validated['barber_id']) ? (int) $validated['barber_id'] : null);
        $serviceId = isset($validated['service_id']) ? (int) $validated['service_id'] : null;
        if ($barberId !== null && ! $canManageAppointments && $barberId !== $barber?->id) {
            abort(403);
        }
        if ($barberId !== null && ! $barbershop->barbers()->whereKey($barberId)->where('active', true)->exists()) {
            throw ValidationException::withMessages(['barber_id' => 'Selecciona un barbero activo de esta barbería.']);
        }
        if ($serviceId !== null && ! $barbershop->services()->whereKey($serviceId)->where('active', true)->exists()) {
            throw ValidationException::withMessages(['service_id' => 'Selecciona un servicio activo de esta barbería.']);
        }

        $sortColumns = [
            'time' => 'appointments.starts_at',
            'customer' => static function ($query, string $direction): void {
                $query->orderBy(Customer::query()->select('name')->whereColumn('customers.id', 'appointments.customer_id'), $direction);
            },
            'service' => static function ($query, string $direction): void {
                $query->orderBy(Service::query()->select('name')->whereColumn('services.id', 'appointments.service_id'), $direction);
            },
            'barber' => static function ($query, string $direction): void {
                $query->orderBy(Barber::query()->select('display_name')->whereColumn('barbers.id', 'appointments.barber_id'), $direction);
            },
        ];
        $sortState = TableSort::state($request, $sortColumns, 'time');
        $appointmentsQuery = $barbershop->appointments()->getQuery()
            ->with(['barber', 'service', 'customer', 'events'])
            ->where('status', Appointment::STATUS_SCHEDULED)
            ->whereDate('starts_at', $date)
            ->when($barber !== null, fn ($query) => $query->where('barber_id', $barber->id));
        if ($sortState['requested']) {
            TableSort::apply($appointmentsQuery, $sortColumns, $sortState['sort'], $sortState['direction']);
        } else {
            $appointmentsQuery->orderBy('starts_at')->orderBy('appointments.id');
        }
        $appointments = $appointmentsQuery->get();
        $restorableAppointments = $canManageAppointments
            ? $barbershop->appointments()
                ->with(['barber', 'service', 'customer', 'events'])
                ->where('status', '!=', Appointment::STATUS_SCHEDULED)
                ->whereDate('starts_at', $date)
                ->orderBy('starts_at')
                ->get()
            : collect();

        $activeBarbers = $canManageAppointments
            ? $barbershop->barbers()->where('active', true)->with(['user', 'availabilities'])->orderBy('display_name')->get()
            : new Collection([$barber]);
        $activeServices = $canCreateAppointments
            ? $barbershop->services()->where('active', true)->with(['barbers:id'])->orderBy('name')->get()
            : collect();
        $agenda = $tenantAgenda->build(
            $barbershop,
            $date,
            $view,
            $barberId,
            $serviceId,
            $validated['status'] ?? null,
            $canManageAppointments,
            $canCreateAppointments,
            $activeBarbers,
            $activeServices,
            $sortState,
            $personal,
        );
        if ($request->expectsJson()) {
            return response()->json($agenda);
        }

        return view('tenant.appointments-index', [
            'agenda' => $agenda,
            'barbershop' => $barbershop,
            'appointments' => $appointments,
            'restorableAppointments' => $restorableAppointments,
            'sortState' => $sortState,
            'date' => $date,
            'barbers' => $canManageAppointments ? $activeBarbers : collect(),
            'services' => $activeServices,
            'customers' => $canCreateAppointments ? $barbershop->customers()->orderBy('name')->get() : collect(),
            'roleLabel' => TenantDashboard::roleLabel($membership),
            'canManageMembers' => $canManageAppointments,
            'canManageAppointments' => $canManageAppointments,
            'canCreateAppointments' => $canCreateAppointments,
            'barber' => $barber,
            'personalSpace' => $personal,
            'personalRoutes' => $personal ? $this->personalAppointmentRoutes($barbershop) : [],
        ]);
    }

    public function personalStore(Request $request, Barbershop $barbershop, AppointmentScheduler $scheduler, AppointmentPushDispatcher $pushDispatcher, AppointmentHistory $history): RedirectResponse|JsonResponse
    {
        return $this->store($request, $barbershop, $scheduler, $pushDispatcher, $history, true);
    }

    public function store(Request $request, Barbershop $barbershop, AppointmentScheduler $scheduler, AppointmentPushDispatcher $pushDispatcher, AppointmentHistory $history, bool $personal = false): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $membership = TenantDashboard::membershipFor($user, $barbershop);
        $canManageAppointments = ! $personal && ($user->is_platform_admin || $membership?->canManageTenant() === true);
        $isBarber = $personal || (! $canManageAppointments && $membership?->canWorkAsBarber() === true);
        abort_unless($personal || $canManageAppointments || $isBarber, 403);

        $barber = $personal
            ? $this->personalBarber($request, $barbershop)
            : ($isBarber && ! $canManageAppointments
                ? $barbershop->barbers()->where('user_id', $user->id)->where('active', true)->firstOrFail()
                : null);

        $validated = $request->validate([
            'barber_id' => $personal ? ['prohibited'] : ($canManageAppointments ? [
                'required',
                'integer',
                Rule::exists(Barber::class, 'id')->where(fn ($query) => $query
                    ->where('barbershop_id', $barbershop->id)
                    ->where('active', true)),
            ] : ['prohibited']),

            'service_id' => [
                'required',
                'integer',
                Rule::exists(Service::class, 'id')->where(fn ($query) => $query
                    ->where('barbershop_id', $barbershop->id)
                    ->where('active', true)),
            ],
            'customer_id' => [
                ...($isBarber ? ['required_without:new_customer_name'] : []),
                'nullable',
                'prohibits:new_customer_name',
                'integer',
                Rule::exists(Customer::class, 'id')->where(fn ($query) => $query
                    ->where('barbershop_id', $barbershop->id)),
            ],
            'new_customer_name' => [
                ...($isBarber ? ['required_without:customer_id'] : []),
                'nullable',
                'prohibits:customer_id',
                'string',
                'max:255',
                'not_regex:/^\\s*$/u',
            ],
            'starts_at' => ['required', 'date_format:Y-m-d\TH:i'],
        ]);

        $barber ??= $barbershop->barbers()->whereKey($validated['barber_id'])->firstOrFail();
        $service = $barbershop->services()->whereKey($validated['service_id'])->firstOrFail();
        if (! $barber->services()->whereKey($service->id)->exists()) {
            throw ValidationException::withMessages(['service_id' => 'El barbero seleccionado no ofrece este servicio.']);
        }
        $customer = isset($validated['customer_id'])
            ? $barbershop->customers()->whereKey($validated['customer_id'])->firstOrFail()
            : null;
        $startsAt = Carbon::createFromFormat('Y-m-d\TH:i', $validated['starts_at'], $barbershop->timezone);

        $appointment = DB::transaction(function () use ($barbershop, $barber, $service, $customer, $validated, $startsAt, $scheduler, $history, $user): Appointment {
            if (isset($validated['new_customer_name'])) {
                $customer = $barbershop->customers()->create([
                    'name' => trim($validated['new_customer_name']),
                    'user_id' => null,
                ]);
            }

            $appointment = $scheduler->schedule(
                barbershop: $barbershop,
                barber: $barber,
                service: $service,
                customer: $customer,
                startsAt: $startsAt,
            );
            $history->record($appointment, 'created', 'staff', $user, null, $appointment->getRawOriginal('starts_at'), null, Appointment::STATUS_SCHEDULED);

            return $appointment;
        });

        $pushDispatcher->dispatch($appointment, $user, 'assigned');

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Cita creada correctamente.'], 201);
        }

        return redirect()
            ->route($personal ? 'tenant.personal.appointments.index' : 'tenant.appointments.index', ['barbershop' => $barbershop, 'date' => substr($validated['starts_at'], 0, 10)])
            ->with('status', 'Cita creada correctamente.');
    }

    public function personalReschedule(Request $request, Barbershop $barbershop, Appointment $appointment, AppointmentScheduler $scheduler, AppointmentPushDispatcher $pushDispatcher, AppointmentHistory $history): RedirectResponse|JsonResponse
    {
        return $this->reschedule($request, $barbershop, $appointment, $scheduler, $pushDispatcher, $history, true);
    }

    public function reschedule(Request $request, Barbershop $barbershop, Appointment $appointment, AppointmentScheduler $scheduler, AppointmentPushDispatcher $pushDispatcher, AppointmentHistory $history, bool $personal = false): RedirectResponse|JsonResponse
    {
        $appointment = $this->authorizeAppointmentAction($request, $barbershop, $appointment, $personal);
        $user = $request->user();
        $canManageAppointments = ! $personal && ($user->is_platform_admin
            || TenantDashboard::membershipFor($user, $barbershop)?->canManageTenant() === true);
        if (! $personal && ! $canManageAppointments && is_numeric($request->input('barber_id'))) {
            $requestedBarber = $barbershop->barbers()->whereKey((int) $request->input('barber_id'))->first();
            abort_if($requestedBarber !== null && $requestedBarber->id !== $appointment->barber_id, 403);
        }
        $validated = $request->validate([
            'starts_at' => ['required', 'date_format:Y-m-d\\TH:i'],
            'barber_id' => $personal ? ['prohibited'] : ($canManageAppointments ? [
                'sometimes', 'required', 'integer', Rule::exists(Barber::class, 'id')->where(fn ($query) => $query
                    ->where('barbershop_id', $barbershop->id)->where('active', true)),
            ] : ['sometimes']),
        ]);
        $targetBarber = $canManageAppointments && isset($validated['barber_id'])
            ? $barbershop->barbers()->whereKey($validated['barber_id'])->where('active', true)->firstOrFail()
            : null;
        $startsAt = Carbon::createFromFormat('Y-m-d\\TH:i', $validated['starts_at'], $barbershop->timezone);
        $appointment = DB::transaction(function () use ($appointment, $startsAt, $targetBarber, $scheduler, $history, $user): Appointment {
            Barber::query()
                ->whereIn('id', array_values(array_unique(array_filter([$appointment->barber_id, $targetBarber?->id]))))
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $locked = Appointment::query()->whereKey($appointment->id)->lockForUpdate()->firstOrFail();
            if ($locked->barber_id !== $appointment->barber_id
                || $locked->getRawOriginal('starts_at') !== $appointment->getRawOriginal('starts_at')
                || $locked->getRawOriginal('ends_at') !== $appointment->getRawOriginal('ends_at')) {
                throw ValidationException::withMessages(['starts_at' => 'La cita fue modificada por otra persona. Actualiza la agenda antes de reprogramar.']);
            }
            $before = $locked->getRawOriginal('starts_at');
            $beforeBarberId = $locked->barber_id;
            $rescheduled = $scheduler->reschedule($locked, $startsAt, targetBarber: $targetBarber, preserveDuration: true);
            if ($before !== $rescheduled->getRawOriginal('starts_at') || $beforeBarberId !== $rescheduled->barber_id) {
                $history->record($rescheduled, 'rescheduled', 'staff', $user, $before, $rescheduled->getRawOriginal('starts_at'), Appointment::STATUS_SCHEDULED, Appointment::STATUS_SCHEDULED);
            }

            return $rescheduled;
        });
        abort_unless($user instanceof User, 403);
        $pushDispatcher->dispatch($appointment, $user, 'rescheduled');

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Cita reprogramada correctamente.']);
        }

        return redirect()
            ->route($personal ? 'tenant.personal.appointments.index' : 'tenant.appointments.index', ['barbershop' => $barbershop, 'date' => substr($validated['starts_at'], 0, 10)])
            ->with('status', 'Cita reprogramada correctamente.');
    }

    public function restorePreview(Request $request, Barbershop $barbershop, Appointment $appointment, AppointmentRestoration $restoration): View
    {
        [$appointment, $user] = $this->authorizeAppointmentRestoration($request, $barbershop, $appointment);
        $validated = $request->validate(['event' => ['required', 'integer', 'min:1']]);
        $event = $restoration->findRecoverableEvent($appointment, (int) $validated['event']);
        abort_unless(
            $appointment->getRawOriginal('starts_at') === $event->getRawOriginal('after_starts_at')
                && $appointment->status === $event->after_status,
            404,
        );

        return view('tenant.appointments-restore', [
            'barbershop' => $barbershop,
            'appointment' => $appointment->load(['barber', 'service', 'customer']),
            'event' => $event,
            'roleLabel' => TenantDashboard::roleLabel(TenantDashboard::membershipFor($user, $barbershop)),
            'canManageMembers' => true,
        ]);
    }

    public function restore(AppointmentRestorationRequest $request, Barbershop $barbershop, Appointment $appointment, AppointmentRestoration $restoration, AppointmentScheduler $scheduler, AppointmentHistory $history, SecurityAuditLogger $auditLogger): RedirectResponse|JsonResponse
    {
        [$appointment, $user] = $this->authorizeAppointmentRestoration($request, $barbershop, $appointment);
        $validated = $request->validated();
        $event = $restoration->findRecoverableEvent($appointment, (int) $validated['event_id']);
        $restored = $restoration->restore($barbershop, $appointment, $event, $validated, $user, $scheduler, $history, $auditLogger);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'La cita se recuperó desde el historial.']);
        }

        return redirect()
            ->route('tenant.appointments.index', [
                'barbershop' => $barbershop,
                'date' => substr($restored->getRawOriginal('starts_at'), 0, 10),
            ])
            ->with('status', 'La cita se recuperó desde el historial.');
    }

    public function personalCancel(Request $request, Barbershop $barbershop, Appointment $appointment, AppointmentPushDispatcher $pushDispatcher, AppointmentHistory $history): RedirectResponse|JsonResponse
    {
        return $this->transition($request, $barbershop, $appointment, Appointment::STATUS_CANCELLED, 'Cita cancelada.', $pushDispatcher, $history, true);
    }

    public function cancel(Request $request, Barbershop $barbershop, Appointment $appointment, AppointmentPushDispatcher $pushDispatcher, AppointmentHistory $history): RedirectResponse|JsonResponse
    {
        return $this->transition($request, $barbershop, $appointment, Appointment::STATUS_CANCELLED, 'Cita cancelada.', $pushDispatcher, $history);
    }

    public function personalComplete(Request $request, Barbershop $barbershop, Appointment $appointment, AppointmentHistory $history): RedirectResponse|JsonResponse
    {
        return $this->transition($request, $barbershop, $appointment, Appointment::STATUS_COMPLETED, 'Cita marcada como completada.', null, $history, true);
    }

    public function complete(Request $request, Barbershop $barbershop, Appointment $appointment, AppointmentHistory $history): RedirectResponse|JsonResponse
    {
        return $this->transition($request, $barbershop, $appointment, Appointment::STATUS_COMPLETED, 'Cita marcada como completada.', null, $history);
    }

    public function personalNoShow(Request $request, Barbershop $barbershop, Appointment $appointment, AppointmentHistory $history): RedirectResponse|JsonResponse
    {
        return $this->transition($request, $barbershop, $appointment, Appointment::STATUS_NO_SHOW, 'Cita marcada como no asistió.', null, $history, true);
    }

    public function noShow(Request $request, Barbershop $barbershop, Appointment $appointment, AppointmentHistory $history): RedirectResponse|JsonResponse
    {
        return $this->transition($request, $barbershop, $appointment, Appointment::STATUS_NO_SHOW, 'Cita marcada como no asistió.', null, $history);
    }

    private function transition(Request $request, Barbershop $barbershop, Appointment $appointment, string $status, string $message, ?AppointmentPushDispatcher $pushDispatcher, AppointmentHistory $history, bool $personal = false): RedirectResponse|JsonResponse
    {
        $appointment = $this->authorizeAppointmentAction($request, $barbershop, $appointment, $personal);

        DB::transaction(function () use ($appointment, $barbershop, $status, $history, $request): void {
            Barber::query()->whereKey($appointment->barber_id)->lockForUpdate()->firstOrFail();
            $lockedAppointment = Appointment::query()->whereKey($appointment->id)->lockForUpdate()->firstOrFail();

            abort_unless($lockedAppointment->status === Appointment::STATUS_SCHEDULED, 404);
            if (in_array($status, [Appointment::STATUS_COMPLETED, Appointment::STATUS_NO_SHOW], true) && ! $lockedAppointment->hasStarted($barbershop->timezone)) {
                throw ValidationException::withMessages(['starts_at' => 'La asistencia solo se puede confirmar después de la hora de inicio de la cita.']);
            }
            $before = $lockedAppointment->getRawOriginal('starts_at');
            $lockedAppointment->update(['status' => $status]);
            $history->record($lockedAppointment, $status, 'staff', $request->user(), $before, $before, Appointment::STATUS_SCHEDULED, $status);
        });

        if ($status === Appointment::STATUS_CANCELLED && $pushDispatcher !== null) {
            $user = $request->user();
            abort_unless($user instanceof User, 403);
            $pushDispatcher->dispatch($appointment, $user, 'cancelled');
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => $message]);
        }

        return redirect()
            ->route($personal ? 'tenant.personal.appointments.index' : 'tenant.appointments.index', ['barbershop' => $barbershop, 'date' => $appointment->starts_at->toDateString()])
            ->with('status', $message);
    }

    /** @return array{0: Appointment, 1: User} */
    private function authorizeAppointmentRestoration(Request $request, Barbershop $barbershop, Appointment $appointment): array
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $appointment = $barbershop->appointments()->whereKey($appointment->id)->firstOrFail();
        $membership = TenantDashboard::membershipFor($user, $barbershop);
        $canRestore = $user->is_platform_admin || $membership?->canManageTenant() === true;
        abort_unless($canRestore, 403);

        return [$appointment, $user];
    }

    private function authorizeAppointmentAction(Request $request, Barbershop $barbershop, Appointment $appointment, bool $personal = false): Appointment
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        if ($personal) {
            $barber = $this->personalBarber($request, $barbershop);
            $appointment = $barbershop->appointments()->whereKey($appointment->id)->where('barber_id', $barber->id)->firstOrFail();
        } else {
            $appointment = $barbershop->appointments()->whereKey($appointment->id)->firstOrFail();
        }
        $membership = TenantDashboard::membershipFor($user, $barbershop);
        $canManageAppointments = ! $personal && ($user->is_platform_admin || $membership?->canManageTenant() === true);

        if (! $personal && ! $canManageAppointments) {
            abort_unless($membership?->canWorkAsBarber() === true, 403);
            $barber = $barbershop->barbers()->where('user_id', $user->id)->where('active', true)->firstOrFail();
            abort_unless($appointment->barber_id === $barber->id, 403);
        }

        abort_unless($appointment->status === Appointment::STATUS_SCHEDULED, 404);

        return $appointment;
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

        return $barbershop->barbers()
            ->where('user_id', $user->id)
            ->where('active', true)
            ->firstOrFail();
    }

    /** @return array<string, string> */
    private function personalAppointmentRoutes(Barbershop $barbershop): array
    {
        return [
            'index' => route('tenant.personal.appointments.index', $barbershop, false),
            'store' => route('tenant.personal.appointments.store', $barbershop, false),
            'reschedule' => route('tenant.personal.appointments.reschedule', [$barbershop, '__appointment__'], false),
            'cancel' => route('tenant.personal.appointments.cancel', [$barbershop, '__appointment__'], false),
            'complete' => route('tenant.personal.appointments.complete', [$barbershop, '__appointment__'], false),
            'noShow' => route('tenant.personal.appointments.no-show', [$barbershop, '__appointment__'], false),
        ];
    }
}
