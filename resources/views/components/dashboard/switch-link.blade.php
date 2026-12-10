@props(['barbershop', 'view'])

<a href="{{ route('tenant.dashboard', ['barbershop' => $barbershop, 'view' => $view]) }}"
    class="inline-flex min-h-11 items-center justify-center rounded-lg border border-barvelio-border px-3 py-2 text-center text-sm font-semibold text-barvelio-gold-soft hover:bg-barvelio-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold focus-visible:ring-offset-2 focus-visible:ring-offset-barvelio-canvas">
    {{ $slot }}
</a>
