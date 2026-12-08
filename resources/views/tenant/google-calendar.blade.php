<x-tenant-layout :barbershop="$barbershop" :role-label="$roleLabel" active-page="google-calendar">
    <div class="mx-auto max-w-3xl space-y-6">
        <header>
            <h1 class="text-2xl font-bold tracking-[-0.03em] text-barvelio-ivory sm:text-3xl">Google Calendar</h1>
            <p class="mt-1 text-sm leading-6 text-barvelio-subtle">Conecta tu calendario personal de trabajo para organizar tus citas de {{ config('app.name', 'Barvel') }}.</p>
        </header>

        @if (session('calendar_error'))
            <p class="rounded-lg border border-barvelio-gold/40 bg-barvelio-gold/10 px-4 py-3 text-sm text-barvelio-gold-soft" role="alert">{{ session('calendar_error') }}</p>
        @endif

        @if ($syncStatus === 'reconnect_needed')
            <section class="space-y-4 rounded-xl border border-barvelio-gold/40 bg-barvelio-surface p-5 sm:p-6" role="status">
                <p class="font-semibold text-barvelio-gold-soft">Vuelve a conectar Google Calendar</p>
                <p class="text-sm leading-6 text-barvelio-muted">{{ $syncError ?: 'La autorización de Google necesita renovarse.' }}</p>
                <form method="POST" action="{{ route('tenant.google-calendar.connect', $barbershop) }}">
                    @csrf
                    <button type="submit" class="inline-flex min-h-11 items-center rounded-lg bg-barvelio-gold px-4 py-2.5 text-sm font-semibold text-barvelio-dark">Conectar de nuevo</button>
                </form>
            </section>
        @elseif ($connected)
            <section class="space-y-4 rounded-xl border border-barvelio-border bg-barvelio-surface p-5 sm:p-6">
                <p class="font-semibold text-emerald-200">Google Calendar conectado</p>
                <p class="text-sm leading-6 text-barvelio-muted">Las futuras citas se administrarán en el calendario dedicado de {{ config('app.name', 'Barvel') }}.</p>
                @include('tenant.partials.google-calendar-invitation-settings', ['connection' => $connection, 'barbershop' => $barbershop])
                <form method="POST" action="{{ route('tenant.google-calendar.disconnect', $barbershop) }}">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="inline-flex min-h-11 items-center rounded-lg border border-barvelio-border px-4 py-2.5 text-sm font-semibold text-barvelio-muted hover:bg-barvelio-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold">Desconectar Google Calendar</button>
                </form>
            </section>
        @else
            <section class="space-y-4 rounded-xl border border-barvelio-border bg-barvelio-surface p-5 sm:p-6">
                <p class="text-sm leading-6 text-barvelio-muted">Se creará un calendario dedicado de {{ config('app.name', 'Barvel') }} en tu cuenta de Google. Puedes desconectarlo cuando quieras; el calendario y sus eventos no se eliminarán.</p>
                <form method="POST" action="{{ route('tenant.google-calendar.connect', $barbershop) }}">
                    @csrf
                    <button type="submit" class="inline-flex min-h-11 items-center justify-center rounded-lg bg-barvelio-gold px-5 py-2.5 text-sm font-semibold text-barvelio-dark hover:bg-barvelio-gold-soft focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold">Conectar Google Calendar</button>
                </form>
            </section>
        @endif

        <p class="text-xs text-barvelio-subtle">Iconos de <a href="https://icons8.com/icon/UJGaYqXaHWdp/google-calendar" class="underline underline-offset-2 hover:text-barvelio-muted">Icons8</a>.</p>
    </div>
</x-tenant-layout>
