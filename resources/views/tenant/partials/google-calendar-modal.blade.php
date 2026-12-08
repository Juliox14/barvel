@php
    $googleCalendarConnected = $googleCalendarConnection?->connected_at !== null;
    $googleCalendarNeedsReconnect = $googleCalendarConnection?->sync_status === 'reconnect_needed';
@endphp

<x-modal name="google-calendar-connection" max-width="md" backdrop-class="bg-black/65" focusable>
    <div id="google-calendar-connection-dialog" class="space-y-5 bg-barvelio-surface p-5 text-left sm:p-6" role="dialog" aria-modal="true" aria-labelledby="google-calendar-connection-title">
        <header>
            <h2 id="google-calendar-connection-title" class="text-lg font-semibold text-barvelio-ivory">Google Calendar</h2>
            <p class="mt-2 text-sm leading-6 text-barvelio-muted">Conecta tu calendario personal para organizar tus citas de {{ config('app.name', 'Barvel') }}. Se creará un calendario dedicado que puedes desconectar cuando quieras; tus eventos no se eliminarán.</p>
        </header>

        @if (session('calendar_error'))
            <p class="rounded-lg border border-barvelio-gold/40 bg-barvelio-gold/10 px-4 py-3 text-sm text-barvelio-gold-soft" role="alert">{{ session('calendar_error') }}</p>
        @endif

        @if ($googleCalendarNeedsReconnect)
            <p class="text-sm leading-6 text-barvelio-gold-soft" role="status">La autorización de Google necesita renovarse. Vuelve a conectar tu cuenta para continuar sincronizando.</p>
        @elseif ($googleCalendarConnected)
            <p class="text-sm font-semibold text-emerald-200" role="status">Google Calendar conectado.</p>
            @include('tenant.partials.google-calendar-invitation-settings', ['connection' => $googleCalendarConnection, 'barbershop' => $barbershop])
        @else
            <p class="text-sm text-barvelio-subtle" role="status">Todavía no hay una cuenta de Google conectada.</p>
        @endif

        @if ($googleCalendarNeedsReconnect || ! $googleCalendarConnected)
            <form method="POST" action="{{ route('tenant.google-calendar.connect', $barbershop) }}">
                @csrf
                <button type="submit" class="inline-flex min-h-11 w-full items-center justify-center rounded-lg bg-barvelio-gold px-4 py-2.5 text-sm font-semibold text-barvelio-dark transition hover:bg-barvelio-gold-soft focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold">Continuar con Google</button>
            </form>
        @else
            <form method="POST" action="{{ route('tenant.google-calendar.disconnect', $barbershop) }}">
                @csrf
                @method('DELETE')
                <button type="submit" class="inline-flex min-h-11 w-full items-center justify-center rounded-lg border border-barvelio-border px-4 py-2.5 text-sm font-semibold text-barvelio-muted transition hover:bg-barvelio-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold">Desconectar Google Calendar</button>
            </form>
        @endif

        <div class="flex justify-end">
            <button type="button" x-on:click="$dispatch('close')" class="min-h-11 rounded-lg px-4 py-2 text-sm font-semibold text-barvelio-muted transition hover:bg-barvelio-surface-muted hover:text-barvelio-ivory focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold">Cerrar</button>
        </div>
    </div>
</x-modal>
