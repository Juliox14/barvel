<?php

namespace App\Http\Controllers;

use App\Models\Appointment;
use App\Models\Barbershop;
use App\Notifications\PublicBookingConfirmed;
use App\Support\AppointmentHistory;
use App\Support\AppointmentPushDispatcher;
use App\Support\AppointmentScheduler;
use App\Support\GuestBookingVerification;
use App\Support\GuestCustomerResolver;
use App\Support\ModuleContainment;
use App\Support\PublicBookingAvailability;
use App\Support\PublicBookingManagement;
use App\Support\PublicBookingServiceGroups;
use App\Support\ServicePriceResolver;
use App\Support\TenantBranding;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class PublicBookingController extends Controller
{
    public function create(Request $request, Barbershop $barbershop, PublicBookingAvailability $availability, PublicBookingServiceGroups $serviceGroups, ServicePriceResolver $priceResolver): Response|JsonResponse
    {
        $this->ensureAvailable($barbershop);
        $validated = $request->validate([
            'service_id' => ['nullable', 'integer'],
            'barber_id' => ['nullable', 'string', 'regex:/\A(?:[0-9]+|any)\z/'],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $today = CarbonImmutable::today($barbershop->timezone);
        $date = $validated['date'] ?? $today->format('Y-m-d');
        $this->ensureDate($barbershop, $date);
        $barbers = $barbershop->barbers()->bookable($barbershop)->orderBy('display_name')->get();
        $barberId = $validated['barber_id'] ?? null;
        $anyBarber = $barberId === 'any';
        abort_if($barberId !== null && ! $anyBarber && ! $barbers->contains('id', (int) $barberId), 404);
        $services = $barberId === null
            ? collect()
            : $barbershop->services()
                ->where('active', true)
                ->whereHas('barbers', function ($query) use ($barberId, $anyBarber, $barbershop): void {
                    $query->bookable($barbershop);
                    if (! $anyBarber) {
                        $query->whereKey((int) $barberId);
                    }
                })
                ->with('category')
                ->orderBy('name')
                ->orderBy('id')
                ->get();
        $groups = $serviceGroups->group($services);
        $service = isset($validated['service_id']) ? $services->firstWhere('id', $validated['service_id']) : null;
        abort_if(isset($validated['service_id']) && $service === null, 404);
        $selectedBarber = $barberId === null || $anyBarber ? null : $barbers->firstWhere('id', (int) $barberId);

        if ($selectedBarber !== null) {
            $effectivePrices = $priceResolver->resolveMany($barbershop, $selectedBarber, $services);

            foreach ($services as $listedService) {
                $listedService->effective_price = $effectivePrices[$listedService->id];
            }
        } elseif ($anyBarber) {
            foreach ($services as $listedService) {
                $eligibleBarbers = $barbers->filter(fn ($barber) => $barber->services()->whereKey($listedService->id)->exists());
                $prices = $eligibleBarbers->map(fn ($barber): string => $priceResolver->resolve($barbershop, $barber, $listedService));
                $minimumPrice = $prices->sort(fn (string $left, string $right): int => (float) $left <=> (float) $right)->first();
                $listedService->effective_price = $minimumPrice;
                $listedService->price_from = $minimumPrice;
            }
        }

        if ($request->expectsJson()) {
            $orderedServices = collect($groups)->flatMap(fn (array $group) => $group['services'])->values();

            return response()->json([
                'services' => $orderedServices->map(fn ($service): array => [
                    'id' => $service->id,
                    'name' => $service->name,
                    'description' => $service->description,
                    'price' => $service->effective_price,
                    'price_from' => $service->price_from ?? null,
                    'duration_minutes' => $service->duration_minutes,
                    'category_id' => $service->service_category_id,
                    'category_name' => $service->category?->name,
                ])->values(),
            ])->header('Cache-Control', 'no-store, private');
        }

        return response()->view('public.booking', [
            'barbershop' => $barbershop, 'branding' => TenantBranding::resolve($barbershop),
            'services' => $services, 'serviceGroups' => $groups, 'barbers' => $barbers, 'service' => $service, 'barberId' => $barberId,
            'anyBarber' => $anyBarber,
            'date' => $date, 'today' => $today->format('Y-m-d'), 'lastDate' => $today->addDays(90)->format('Y-m-d'),
            'slots' => $service ? $availability->slots($barbershop, $service, $date, $anyBarber ? null : ($barberId === null ? null : (int) $barberId), $anyBarber ? $barbershop->booking_assignment_policy : null) : [],
            'verifiedAccount' => $request->user()?->email_verified_at !== null,
        ])->header('Cache-Control', 'no-store, private');
    }

    public function summary(Request $request, Barbershop $barbershop, PublicBookingAvailability $availability, GuestBookingVerification $verification, ServicePriceResolver $priceResolver): Response|JsonResponse
    {
        $this->ensureAvailable($barbershop);
        $validated = $request->validate([
            'service_id' => ['required', 'integer'],
            'barber_id' => ['sometimes', 'nullable', 'string', 'regex:/\A(?:[0-9]+|any)\z/'],
            'slot' => ['required', 'string', 'regex:/\A\d+\|\d{4}-\d{2}-\d{2}T\d{2}:\d{2}\z/'],
            'name' => ['required', 'string', 'max:255', 'not_regex:/^\s*$/u'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
        ]);
        $account = $request->user()?->email_verified_at !== null ? $request->user() : null;
        $email = mb_strtolower(trim($account?->email ?? $validated['email']));
        abort_unless($account !== null || $verification->verified($request, $barbershop, $email), 403, 'Verifica tu correo antes de continuar.');
        [$barberId, $startsAt] = explode('|', $validated['slot'], 2);
        $date = substr($startsAt, 0, 10);
        $this->ensureDate($barbershop, $date);
        $service = $barbershop->services()->where('active', true)->findOrFail($validated['service_id']);
        $requestedBarber = $validated['barber_id'] ?? null;
        $isAnyBarber = $requestedBarber === 'any';
        if ($requestedBarber !== null && ! $isAnyBarber && (int) $requestedBarber !== (int) $barberId) {
            throw ValidationException::withMessages(['slot' => 'El profesional no coincide con el horario elegido. Selecciona otro horario.']);
        }
        $candidateSlots = $availability->slots(
            $barbershop,
            $service,
            $date,
            $isAnyBarber ? null : (int) $barberId,
            $isAnyBarber ? $barbershop->booking_assignment_policy : null,
        );
        $slot = collect($candidateSlots)->first(fn (array $candidate): bool => $candidate['starts_at'] === $startsAt && (int) $candidate['barber_id'] === (int) $barberId);
        if ($slot === null) {
            throw ValidationException::withMessages(['slot' => 'Ese horario ya no está disponible para el profesional asignado. Selecciona otro.']);
        }
        $barber = $barbershop->barbers()->bookable($barbershop)->findOrFail($slot['barber_id']);
        $price = $priceResolver->resolve($barbershop, $barber, $service);

        $draftId = Str::random(64);
        $summary = [
            'service' => $service->name, 'barber' => $slot['barber_name'], 'starts_at' => $startsAt,
            'timezone' => $barbershop->timezone, 'price' => $price, 'duration' => $service->duration_minutes,
            'name' => trim($validated['name']), 'email' => $email, 'phone' => $validated['phone'] ?? null,
        ];
        Cache::put($this->draftKey($request, $barbershop, $draftId), [
            'user_id' => $account?->id, 'service_id' => $service->id, 'barber_id' => $slot['barber_id'],
            'summary' => $summary,
        ], 600);

        return $this->respond($request, $barbershop, 'public.booking-summary', ['draft_id' => $draftId, 'draft_barber_id' => $slot['barber_id'], 'draft_service_id' => $service->id, 'summary' => $summary]);
    }

    public function store(Request $request, Barbershop $barbershop, PublicBookingAvailability $availability, AppointmentScheduler $scheduler, GuestBookingVerification $verification, AppointmentHistory $history, GuestCustomerResolver $guestCustomers, AppointmentPushDispatcher $pushDispatcher, ServicePriceResolver $priceResolver): Response|JsonResponse|RedirectResponse
    {
        $this->ensureAvailable($barbershop);
        $validated = $request->validate(['draft_id' => ['required', 'string', 'size:64', 'alpha_num:ascii']]);
        $key = $this->draftKey($request, $barbershop, $validated['draft_id']);
        $response = Cache::lock($key.':lock', 30)->get(function () use ($key, $request, $barbershop, $availability, $scheduler, $verification, $history, $guestCustomers, $pushDispatcher, $priceResolver): Response|JsonResponse|RedirectResponse {
            $draft = Cache::get($key);
            abort_unless(is_array($draft), 404, 'El resumen venció. Selecciona nuevamente tu horario.');
            $account = $request->user()?->email_verified_at !== null ? $request->user() : null;
            abort_unless(($draft['user_id'] ?? null) === $account?->id, 403);
            if (isset($draft['receipt'])) {
                return $this->respond($request, $barbershop, 'public.booking-confirmed', $draft['receipt']);
            }
            $summary = $draft['summary'];
            abort_unless($account !== null || $verification->verified($request, $barbershop, $summary['email']), 403, 'La verificación venció. Verifica tu correo nuevamente.');
            if ($account !== null && mb_strtolower(trim($account->email)) !== $summary['email']) {
                abort(403);
            }
            $startsAt = CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $summary['starts_at'], $barbershop->timezone);
            if (! $startsAt->isFuture()) {
                throw ValidationException::withMessages(['slot' => 'Ese horario ya pasó. Selecciona otro.']);
            }
            try {
                $appointment = DB::transaction(function () use ($barbershop, $availability, $draft, $summary, $account, $startsAt, $scheduler, $history, $guestCustomers, $priceResolver): Appointment {
                    $barber = $barbershop->barbers()->bookable($barbershop)->find($draft['barber_id']);
                    $service = $barbershop->services()->where('active', true)->find($draft['service_id']);
                    if ($barber === null || $service === null) {
                        throw ValidationException::withMessages(['slot' => 'El horario o el profesional ya no está disponible. Elige otro horario.']);
                    }
                    $date = substr($summary['starts_at'], 0, 10);
                    $stillAvailable = collect($availability->slots($barbershop, $service, $date, $barber->id))
                        ->contains(fn (array $slot): bool => $slot['starts_at'] === $summary['starts_at']);
                    if (! $stillAvailable) {
                        throw ValidationException::withMessages(['slot' => 'Ese horario ya no está disponible para el profesional asignado. Elige otro horario.']);
                    }
                    try {
                        $price = $priceResolver->resolve($barbershop, $barber, $service);
                    } catch (ValidationException) {
                        throw ValidationException::withMessages(['slot' => 'El servicio ya no está disponible para el profesional asignado. Elige otro horario.']);
                    }
                    if ($price !== $summary['price'] || $service->duration_minutes !== $summary['duration']) {
                        throw ValidationException::withMessages(['slot' => 'El servicio cambió. Revisa un nuevo resumen antes de confirmar.']);
                    }
                    $customer = $account !== null
                        ? $barbershop->customers()->where('user_id', $account->id)->orderBy('id')->first()
                        : null;
                    $customer ??= $guestCustomers->resolve($barbershop, [
                        'name' => $summary['name'], 'email' => $summary['email'], 'phone' => $summary['phone'],
                    ], emailVerified: true);

                    $appointment = $scheduler->schedule($barbershop, $barber, $service, $customer, $startsAt, $summary['price']);
                    $history->record(
                        $appointment,
                        'created',
                        $account === null ? 'guest' : 'customer',
                        $account,
                        null,
                        $appointment->getRawOriginal('starts_at'),
                        null,
                        Appointment::STATUS_SCHEDULED,
                    );

                    return $appointment;
                });
            } catch (ValidationException $exception) {
                if ($request->expectsJson()) {
                    throw $exception;
                }

                return redirect()->route('public.booking.create', [
                    'barbershop' => $barbershop, 'barber_id' => $draft['barber_id'], 'service_id' => $draft['service_id'], 'date' => substr($summary['starts_at'], 0, 10),
                ])->withErrors(['slot' => array_merge(...array_values($exception->errors()))])->withInput([
                    'name' => $summary['name'], 'email' => $summary['email'], 'phone' => $summary['phone'],
                ]);
            }
            $receipt = ['confirmed' => true, 'appointment_id' => $appointment->id, 'summary' => $summary, 'email_sent' => false];
            $draft['receipt'] = $receipt;
            Cache::put($key, $draft, 600);
            $pushDispatcher->dispatch($appointment, $account, 'assigned');
            $verification->consume($request, $barbershop, $summary['email']);
            try {
                Notification::route('mail', $summary['email'])->notify(new PublicBookingConfirmed(
                    $barbershop->name,
                    $summary,
                    PublicBookingManagement::url($barbershop, $appointment),
                ));
                $receipt['email_sent'] = true;
            } catch (Throwable $exception) {
                report($exception);
            }
            $draft['receipt'] = $receipt;
            Cache::put($key, $draft, 600);

            return $this->respond($request, $barbershop, 'public.booking-confirmed', $receipt);
        });
        abort_if($response === false, 409, 'La confirmación está en curso. Espera unos segundos.');

        return $response;
    }

    private function ensureAvailable(Barbershop $barbershop): void
    {
        abort_unless($barbershop->status === Barbershop::STATUS_ACTIVE, 404);
        abort_if(app(ModuleContainment::class)->isSuspended($barbershop, 'appointments'), 404);
    }

    private function ensureDate(Barbershop $barbershop, string $date): void
    {
        $validator = validator(['date' => $date], ['date' => ['required', 'date_format:Y-m-d']]);
        $validator->validate();
        $today = CarbonImmutable::today($barbershop->timezone);
        if ($date < $today->format('Y-m-d') || $date > $today->addDays(90)->format('Y-m-d')) {
            throw ValidationException::withMessages(['date' => 'Selecciona una fecha entre hoy y los próximos 90 días.']);
        }
    }

    private function draftKey(Request $request, Barbershop $barbershop, string $draftId): string
    {
        return 'public-booking:draft:'.hash_hmac('sha256', $barbershop->id.'|'.$request->session()->getId().'|'.$draftId, (string) config('app.key'));
    }

    /** @param array<string, mixed> $data */
    private function respond(Request $request, Barbershop $barbershop, string $view, array $data): Response|JsonResponse
    {
        if ($request->expectsJson()) {
            return response()->json($data)->header('Cache-Control', 'no-store, private');
        }

        return response()->view($view, $data + ['barbershop' => $barbershop, 'branding' => TenantBranding::resolve($barbershop)])->header('Cache-Control', 'no-store, private');
    }
}
