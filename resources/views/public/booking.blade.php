@php
/** @var \App\Models\Service|null $service */
$preview = $preview ?? false;
$bookingPrice = $service
    ? (($anyBarber && isset($service->price_from)) ? 'Desde $'.$service->price_from : '$'.$service->effective_price)
    : '—';
@endphp

<x-public-booking-layout :barbershop="$barbershop" :branding="$branding" :preview="$preview">
    <div class="bh-public-wizard" data-booking-wizard data-initial-step="{{ $preview ? 1 : ($errors->has('slot') || (old('name') && ! old('slot')) ? 4 : (old('slot') ? 3 : ($barberId === null ? 1 : ($service === null ? 2 : 3)))) }}">
        <section class="bh-public-intro bh-public-intro--editorial" aria-labelledby="booking-heading">
            <div class="bh-public-intro__copy">
                <p class="bh-public-intro__description" @if ($preview) data-branding-preview-description @endif>{{ $branding['description'] ?: $barbershop->name }}</p>
                <h1 id="booking-heading" @if ($preview) data-branding-preview-heading @endif>{{ $branding['booking_heading'] }}</h1>
                <p class="bh-public-intro__note">Puedes reservar sin crear una cuenta.</p>
            </div>
            <div class="bh-public-intro__media">
                @if ($barbershop->brand_cover_path)
                    <img @if ($preview) data-branding-preview-cover @endif src="{{ route('tenant.branding.asset', [$barbershop, 'cover']) }}" alt="" class="bh-public-cover">
                @elseif ($preview)
                    <img data-branding-preview-cover alt="" class="bh-public-cover" hidden>
                @endif
                <div class="bh-public-intro__brand">
                    @if ($barbershop->brand_logo_path)
                        <img @if ($preview) data-branding-preview-logo @endif src="{{ route('tenant.branding.asset', [$barbershop, 'logo']) }}" alt="{{ $barbershop->name }}" width="160" height="160">
                    @else
                        @if ($preview)<img data-branding-preview-logo alt="" width="160" height="160" hidden>@endif
                        <strong @if ($preview) data-branding-preview-logo-fallback @endif>{{ $barbershop->name }}</strong>
                    @endif
                </div>
            </div>
        </section>

        @if ($barbers->isEmpty())
        <section class="bh-public-panel">
            <h2>Aún no hay profesionales para reservar</h2>
            <p>Contacta a la barbería para consultar su disponibilidad.</p>
        </section>
        @else
        @include('public.booking-progress', ['step' => $preview ? 1 : ($barberId === null ? 1 : ($service === null ? 2 : 3))])
        <div class="bh-public-columns bh-public-columns--editorial">
            <form method="GET" @unless ($preview) action="{{ route('public.booking.create', $barbershop) }}" data-availability data-availability-url="{{ route('public.availability', $barbershop) }}" data-booking-url="{{ route('public.booking.create', $barbershop) }}" @endunless class="bh-public-form bh-public-flow">
                <section aria-labelledby="professional-heading" data-step-panel="1" tabindex="-1">
                    <header class="bh-public-section-heading"><span aria-hidden="true">01</span>
                        <h2 id="professional-heading">Elige un profesional</h2>
                    </header>
                    <fieldset class="bh-public-barber-picker" aria-describedby="professional-help">
                        <legend class="sr-only">Selecciona un profesional o cualquiera</legend>
                        <div class="bh-public-barber-picker__options" role="radiogroup" aria-label="Profesionales disponibles">
                            <label class="bh-public-barber-choice bh-public-barber-choice--any">
                                <input type="radio" name="barber_id" value="any" @checked($barberId === 'any') required>
                                <span class="bh-public-barber-choice__avatar" aria-hidden="true"><x-ui.icon name="booking-users" size="24" /><span class="bh-public-barber-choice__check">✓</span></span>
                                <span class="bh-public-barber-choice__name">Cualquiera</span>
                            </label>
                            @foreach ($barbers as $barber)
                            <label class="bh-public-barber-choice">
                                <input type="radio" name="barber_id" value="{{ $barber->id }}" @checked((string) $barberId === (string) $barber->id) required>
                                <span class="bh-public-barber-choice__avatar" aria-hidden="true"><span>{{ mb_strtoupper(mb_substr($barber->display_name, 0, 1)) }}</span><span class="bh-public-barber-choice__check">✓</span></span>
                                <span class="bh-public-barber-choice__name" title="{{ $barber->display_name }}">{{ $barber->display_name }}</span>
                            </label>
                            @endforeach
                        </div>
                        <p id="professional-help" class="bh-public-help">Elige a quién prefieres o deja que encontremos la primera opción disponible.</p>
                    </fieldset>
                </section>
                <section aria-labelledby="service-heading" data-step-panel="2" tabindex="-1" @if ($barberId===null) hidden @endif>
                    <header class="bh-public-section-heading"><span aria-hidden="true">02</span>
                        <h2 id="service-heading">Elige tu servicio</h2><small>Servicios disponibles</small>
                    </header>
                    <fieldset data-service-fieldset @disabled($barberId===null)>
                        <legend class="sr-only">Servicios disponibles</legend>
                        <div data-service-list aria-busy="false">
                            @foreach ($serviceGroups as $group)
                            <h3 class="mb-2">{{ $group['name'] }}</h3>
                            @foreach ($group['services'] as $item)
                            <label class="bh-public-choice bh-public-service">
                                <input type="radio" name="service_id" value="{{ $item->id }}" data-service-name="{{ $item->name }}" data-service-price="{{ $item->effective_price }}" @if ($anyBarber && isset($item->price_from)) data-service-price-from="{{ $item->price_from }}" @endif data-service-duration="{{ $item->duration_minutes }}" @checked($service?->id === $item->id) required>
                                <span class="bh-public-service__details"><strong>{{ $item->name }}</strong>@if ($item->description)<small>{{ $item->description }}</small>@endif<small>{{ $item->duration_minutes }} min</small></span>
                                <span class="bh-public-service__price">@if ($anyBarber && isset($item->price_from))Desde ${{ $item->price_from }}@else${{ $item->effective_price }}@endif</span>
                            </label>
                            @endforeach
                            @endforeach
                        </div>
                        <p data-service-loading class="sr-only" role="status" aria-live="polite" hidden></p>
                        <p data-service-status role="status" @if ($barberId !==null && $services->isNotEmpty()) hidden @endif>{{ $barberId !== null ? 'No hay servicios disponibles para esta selección.' : 'Selecciona un profesional para ver sus servicios.' }}</p>
                    </fieldset>
                </section>
                <section aria-labelledby="slot-heading" data-step-panel="3" tabindex="-1" @if ($preview || $barberId===null) hidden @endif>
                    <header class="bh-public-section-heading"><span aria-hidden="true">03</span>
                        <h2 id="slot-heading">Encuentra tu horario</h2>
                        <p data-slot-status role="status" aria-live="polite" class="bh-public-slot-status">
                            @if (!$service)
                            Selecciona un servicio y una fecha para ver los horarios disponibles.
                            @elseif (empty($slots))
                            No hay horarios disponibles para esta selección. Prueba otra fecha.
                            @else
                            {{ count($slots) }} horarios disponibles. Elige el que mejor te quede.
                            @endif
                        </p>
                    </header>
                    <div class="bh-public-panel bh-public-schedule">
                        <div class="bh-public-filter-row">
                            <div class="bh-public-date-filter">
                                <span class="bh-public-date-label">Fecha</span>
                                <div class="bh-public-dates" data-date-options role="group" aria-label="Fechas cercanas" hidden></div>
                                <details class="bh-public-date-picker" data-date-picker open>
                                    <summary>Elegir otra fecha</summary>
                                    <p data-calendar-status role="status" aria-live="polite"></p>
                                    <div class="bh-public-calendar" data-calendar-grid role="group" aria-label="Calendario de fechas"></div>
                                    <label><span class="sr-only">Fecha de la cita</span><input type="date" name="date" value="{{ $date }}" min="{{ $today }}" max="{{ $lastDate }}" required></label>
                                </details>
                            </div>
                        </div>
                        <button type="submit" class="bh-public-button bh-public-button--secondary bh-public-refresh">Ver horarios disponibles</button>
                        <fieldset data-slot-fieldset @disabled(empty($slots))>
                            <legend>Hora y profesional asignado</legend>
                            <div class="bh-public-slots" data-slot-list aria-busy="false">
                                @foreach ($slots as $slot)
                                <label class="bh-public-choice">
                                    <input type="radio" name="slot" form="public-booking-form" value="{{ $slot['barber_id'] }}|{{ $slot['starts_at'] }}" @if (isset($slot['price'])) data-price="{{ $slot['price'] }}" @endif @checked(old('slot')===$slot['barber_id'].'|'.$slot['starts_at']) required>
                                    <span><strong>{{ substr($slot['starts_at'], 11) }}</strong><small>{{ $slot['barber_name'] }}</small>@if (isset($slot['price']))<small>${{ $slot['price'] }}</small>@endif</span>
                                </label>
                                @endforeach
                            </div>
                        </fieldset>
                        <p class="bh-public-help">Los horarios se muestran en la zona de {{ $barbershop->timezone }}.</p>
                    </div>
                </section>
            </form>
            <aside id="booking-details" class="bh-public-panel bh-public-reservation" aria-labelledby="reservation-heading" data-step-panel="4" tabindex="-1" >
                <header class="bh-public-reservation__heading">
                    <div><span>Paso 04</span>
                        <h2 id="reservation-heading">Tu reserva</h2>
                    </div>
                    <p class="bh-public-reservation__tenant">{{ $barbershop->name }}</p>
                </header>
                <dl class="bh-public-preview">
                    <div>
                        <dt>Servicio</dt>
                        <dd><strong data-booking-service>{{ $service?->name ?? 'Elige un servicio' }}</strong><small data-booking-duration>{{ $service ? $service->duration_minutes.' min' : '—' }}</small></dd>
                        <dd class="bh-public-preview__price" data-booking-price>{{ $bookingPrice }}</dd>
                    </div>
                    <div>
                        <dt>Horario</dt>
                        <dd><span data-booking-date>{{ $date }}</span> · <strong data-booking-time>Elige un horario</strong><small data-booking-barber>Profesional pendiente</small></dd>
                    </div>
                </dl>
                <p data-selected-slot class="sr-only" role="status" aria-live="polite">Selecciona un horario para ver tu elección.</p>
                <form id="public-booking-form" method="POST" @unless ($preview) action="{{ route('public.booking.summary', $barbershop) }}" data-public-booking
                    data-email-verified="{{ $verifiedAccount ? 'true' : 'false' }}" data-availability-ready="{{ empty($slots) ? 'false' : 'true' }}"
                    data-issue-url="{{ route('public.booking.email-code.store', $barbershop) }}" data-verify-url="{{ route('public.booking.email-code.verify', $barbershop) }}" @endunless class="bh-public-form">
                    @csrf
                    <input type="hidden" name="service_id" value="{{ $service?->id }}">
                    <input type="hidden" name="barber_id" value="{{ $barberId }}">
                    <h3 class="sr-only">Tus datos</h3>
                    <label>Tu nombre <input name="name" placeholder="Nombre y apellido" autocomplete="name" maxlength="255" value="{{ old('name', $preview ? null : auth()->user()?->name) }}" required></label>
                    <label>Correo electrónico <input type="email" name="email" placeholder="tu@correo.com" autocomplete="email" maxlength="255" value="{{ old('email', $preview ? null : auth()->user()?->email) }}" @readonly($verifiedAccount) required></label>
                    <label>Teléfono (opcional)<input type="tel" name="phone" placeholder="10 dígitos" autocomplete="tel" maxlength="40" value="{{ old('phone') }}"></label>
                    <div class="bh-public-total"><span>Precio del servicio</span><strong data-booking-price>{{ $bookingPrice }}</strong></div>
                    <button type="submit" class="bh-public-button" data-slot-submit @disabled(empty($slots) || ! $verifiedAccount)>Confirmar reserva</button>
                    <p class="bh-public-help">Revisarás los detalles antes de confirmar tu cita.</p>
                </form>
            </aside>
        </div>
        @if (!$preview && !$verifiedAccount)
        <dialog class="bh-booking-otp" data-booking-otp-dialog aria-labelledby="booking-otp-heading" aria-describedby="booking-otp-help">
            <form method="dialog" class="bh-booking-otp__close-form"><button type="submit" class="bh-booking-otp__close" aria-label="Cerrar verificación">×</button></form>
            <div class="bh-booking-otp__icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m4 7 8 6 8-6"/></svg></div>
            <h2 id="booking-otp-heading">Verifica tu correo</h2>
            <p class="bh-booking-otp__destination">Enviaremos un código a <strong data-booking-otp-email></strong></p>
            <button type="button" class="bh-public-link bh-booking-otp__change" data-booking-otp-change>Cambiar correo</button>
            <fieldset class="bh-booking-otp__digits" aria-describedby="booking-otp-help" data-booking-otp-digits>
                <legend class="sr-only">Código de verificación de seis dígitos</legend>
                @for ($digit = 1; $digit <= 6; $digit++)
                <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="{{ $digit === 1 ? 6 : 1 }}" aria-label="Dígito {{ $digit }} de 6" @if ($digit === 1) autocomplete="one-time-code" @else autocomplete="off" @endif data-booking-otp-digit>
                @endfor
            </fieldset>
            <p id="booking-otp-help" class="sr-only">Ingresa los seis dígitos que enviamos a tu correo.</p>
            <p class="bh-booking-otp__status" role="status" aria-live="polite" aria-atomic="true" data-booking-otp-status></p>
            <button type="button" class="bh-public-button bh-booking-otp__submit" data-booking-otp-submit>Verificar y reservar</button>
            <div class="bh-booking-otp__resend-row"><p class="bh-booking-otp__resend" data-booking-otp-resend></p><button type="button" class="bh-public-link" data-booking-otp-resend-button hidden disabled>Reenviar código</button></div>
            <p class="bh-booking-otp__footer">Tu selección se conserva si cierras esta ventana.</p>
        </dialog>
        <noscript><p class="bh-public-help">Activa JavaScript para verificar tu correo y reservar.</p></noscript>
        @endif
        <nav class="bh-public-mobile-bar" aria-label="Continuar con la reserva">
            <div><strong data-booking-price>{{ $bookingPrice }}</strong><span data-booking-time>Elige un horario</span><small data-booking-service>{{ $service?->name ?? 'Elige un servicio' }}</small></div>
            <div class="bh-public-wizard-actions">
                <button type="button" class="bh-public-button bh-public-button--secondary" data-wizard-back hidden>Volver</button>
                <button type="button" class="bh-public-button" data-wizard-next hidden>Continuar</button>
                @if ($preview)
                    <span class="bh-public-button" data-wizard-fallback aria-disabled="true">Continuar</span>
                @else
                    <a href="#booking-details" class="bh-public-button" data-wizard-fallback>Continuar</a>
                @endif
            </div>
        </nav>
        @endif

        <x-barbershop-location :barbershop="$barbershop" :preview="$preview" />
    </div>
</x-public-booking-layout>