@props(['barbershop', 'blockingMessage' => null])

@if ($blockingMessage)
    @php
        $agenda = route('tenant.appointments.index', $barbershop);
        $parts = explode(' '.$agenda, $blockingMessage, 2);
        $suffix = isset($parts[1]) ? rtrim($parts[1], '.') : null;
        $hasAgendaLink = $suffix !== null && ($suffix === '' || str_starts_with($suffix, '?'));
    @endphp
    <div role="alert" class="space-y-2 rounded-lg border border-rose-400/30 bg-rose-400/10 p-3 text-sm text-rose-200">
        @if ($hasAgendaLink)
            {{ str($parts[0])->before(' Resuelve las citas en') }}
            <a href="{{ $agenda.$suffix }}" class="font-semibold underline underline-offset-4 focus-visible:outline focus-visible:outline-2">Revisar citas pendientes</a>
        @else
            {{ $blockingMessage }}
        @endif
    </div>
@endif
