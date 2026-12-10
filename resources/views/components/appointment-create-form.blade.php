@props(['barbershop', 'date', 'canManageAppointments', 'barbers', 'services', 'customers', 'selectedBarberId' => null, 'agenda' => false, 'storeUrl' => null])

@php
    $selectedCustomerId = old('form_context') === 'create-appointment' ? (string) old('customer_id', '') : '';
@endphp

<form id="appointment-create" x-data="{ customerId: @js($selectedCustomerId), barberId: @js(old('form_context') === 'create-appointment' ? old('barber_id', $selectedBarberId) : $selectedBarberId), serviceId: @js(old('form_context') === 'create-appointment' ? old('service_id', '') : ''), startsAt: @js(old('form_context') === 'create-appointment' ? old('starts_at', $date.'T09:00') : $date.'T09:00') }" @if ($agenda) x-on:agenda-create-prefill.window="barberId = String($event.detail.barberId || ''); serviceId = ''; startsAt = $event.detail.startsAt" @endif method="POST" action="{{ $storeUrl ?? route('tenant.appointments.store', $barbershop) }}" class="space-y-5">
    @csrf
    <input type="hidden" name="form_context" value="create-appointment">
    @if ($canManageAppointments)
        <div>
            <label for="barber_id" class="mb-2 block text-sm font-semibold text-barvelio-muted">Barbero</label>
            <select id="barber_id" name="barber_id" x-model="barberId" x-on:change="serviceId = ''; @unless ($agenda) startsAt = '{{ $date }}T09:00' @endunless" required class="block min-h-11 w-full rounded-lg border border-barvelio-border bg-barvelio-dark px-3 py-2 text-sm text-barvelio-ivory focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold">
                <option value="">Seleccionar barbero</option>
                @foreach ($barbers as $barberOption)
                    <option value="{{ $barberOption->id }}" @selected(old('form_context') === 'create-appointment' && (string) old('barber_id') === (string) $barberOption->id)>{{ $barberOption->display_name }}</option>
                @endforeach
            </select>
        </div>
    @endif
    <div>
        <label for="service_id" class="mb-2 block text-sm font-semibold text-barvelio-muted">Servicio</label>
        <select id="service_id" name="service_id" x-model="serviceId" required class="block min-h-11 w-full rounded-lg border border-barvelio-border bg-barvelio-dark px-3 py-2 text-sm text-barvelio-ivory focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold">
            <option value="">Seleccionar servicio</option>
            @foreach ($services as $service)
                <option value="{{ $service->id }}" data-barber-ids="{{ json_encode($service->barbers->modelKeys()) }}" x-bind:disabled="! barberId || ! JSON.parse($el.dataset.barberIds).includes(Number(barberId))" @selected(old('form_context') === 'create-appointment' && (string) old('service_id') === (string) $service->id)>{{ $service->name }} · {{ $service->duration_minutes }} min</option>
            @endforeach
        </select>
    </div>
    <div>
        <label for="customer_id" class="mb-2 block text-sm font-semibold text-barvelio-muted">Cliente @unless ($canManageAppointments)<span class="font-normal text-barvelio-subtle">(elige uno)</span>@else<span class="font-normal text-barvelio-subtle">(opcional)</span>@endunless</label>
        <select x-model="customerId" id="customer_id" name="customer_id" class="block min-h-11 w-full rounded-lg border border-barvelio-border bg-barvelio-dark px-3 py-2 text-sm text-barvelio-ivory focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold">
            <option value="">{{ $canManageAppointments ? 'Sin cliente' : 'Seleccionar cliente existente' }}</option>
            @foreach ($customers as $customer)
                <option value="{{ $customer->id }}" @selected(old('form_context') === 'create-appointment' && (string) old('customer_id') === (string) $customer->id)>{{ $customer->name }}</option>
            @endforeach
        </select>
    </div>
    <div x-show="! customerId" @if ($selectedCustomerId !== '') style="display: none;" @endif>
        <label for="new_customer_name" class="mb-2 block text-sm font-semibold text-barvelio-muted">Otro (cliente sin registrar)</label>
        <input x-bind:disabled="!! customerId" @disabled($selectedCustomerId !== '') id="new_customer_name" name="new_customer_name" type="text" maxlength="255" value="{{ old('form_context') === 'create-appointment' ? old('new_customer_name') : '' }}" autocomplete="off" class="block min-h-11 w-full rounded-lg border border-barvelio-border bg-barvelio-dark px-3 py-2 text-sm text-barvelio-ivory focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold">
        <p class="mt-1 text-xs text-barvelio-muted">Se guardará como cliente de la barbería, sin crear una cuenta.</p>
    </div>
    <div>
        <label for="starts_at" class="mb-2 block text-sm font-semibold text-barvelio-muted">Inicio</label>
        <input id="starts_at" name="starts_at" type="datetime-local" value="{{ old('form_context') === 'create-appointment' ? old('starts_at', $date.'T09:00') : $date.'T09:00' }}" x-model="startsAt" required class="block min-h-11 w-full rounded-lg border border-barvelio-border bg-barvelio-dark px-3 py-2 text-sm text-barvelio-ivory focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold">
    </div>
</form>
