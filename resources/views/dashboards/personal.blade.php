@php
    $heroContextUrl = ! $dashboard['next'] && in_array($dashboard['next_empty_title'], ['Jornada finalizada', 'Día libre'], true)
        ? $dashboard['schedule']['next_working_url']
        : null;
    $quickActions = collect($heroContextUrl === null && $dashboard['schedule']['next_working_url'] ? [[
        'label' => 'Próxima jornada',
        'url' => $dashboard['schedule']['next_working_url'],
    ]] : []);
@endphp
<div class="dashboard-personal dashboard-personal--{{ $quickActions->isNotEmpty() ? 'with-links' : 'without-links' }} mx-auto grid max-w-[1600px] gap-5 sm:gap-6">
    <header class="dashboard-personal__header flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div class="min-w-0">
            <p class="text-sm font-medium text-barvelio-muted">{{ $dashboard['date_label'] }} · {{ $dashboard['now_label'] }}</p>
            <h1 class="mt-1 text-2xl font-bold tracking-[-0.03em] text-barvelio-ivory sm:text-3xl">¡Hola, {{ $dashboard['greeting'] }}!</h1>
            <p class="mt-1 text-sm text-barvelio-muted"><span>Mi jornada</span> <span class="text-barvelio-subtle">· {{ $barbershop->name }}</span></p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            @if ($dashboard['can_switch'])
                <nav class="flex rounded-lg border border-barvelio-border p-1" aria-label="Cambiar vista del dashboard">
                    <a href="{{ route('tenant.dashboard', ['barbershop' => $barbershop, 'view' => 'business']) }}" class="rounded-md px-3 py-2 text-sm font-medium text-barvelio-muted hover:text-barvelio-ivory focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold">Mi negocio</a>
                    <a href="{{ route('tenant.dashboard', ['barbershop' => $barbershop, 'view' => 'personal']) }}" aria-current="page" class="rounded-md bg-barvelio-gold/10 px-3 py-2 text-sm font-semibold text-barvelio-gold-soft">Mi jornada</a>
                </nav>
            @endif
            <x-dashboard.refresh-button />
            @if ($dashboard['permissions']['create'])
                <a href="{{ route('tenant.appointments.index', ['barbershop' => $barbershop, 'create' => 'appointment']) }}" class="inline-flex min-h-11 items-center justify-center gap-2 rounded-lg bg-barvelio-gold px-4 text-sm font-semibold text-barvelio-dark hover:bg-barvelio-gold-soft focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold focus-visible:ring-offset-2 focus-visible:ring-offset-barvelio-canvas">
                    <x-ui.icon name="add" class="h-4 w-4" />Nueva cita
                </a>
            @endif
        </div>
    </header>

    @php
        $heroWarning = $dashboard['next_empty_title'] === 'Cita pendiente de actualizar';
        $heroIcon = $dashboard['next']
            ? ($dashboard['next_label'] === 'Cita en horario' ? 'services' : 'next')
            : match ($dashboard['next_empty_title']) {
                'Jornada finalizada' => 'finished',
                'Jornada por comenzar' => 'hours',
                'Día libre' => 'day-off',
                'Cita pendiente de actualizar' => 'stale',
                default => 'empty',
            };
        $heroNeutral = in_array($dashboard['next_empty_title'], ['Jornada por comenzar', 'Jornada finalizada', 'Día libre', 'Día cerrado'], true);
        $heroUnavailable = in_array($dashboard['next_empty_title'], ['Horario sin configurar', 'Horario del negocio sin configurar'], true);
        $heroTone = $heroWarning || $heroUnavailable
            ? 'bg-amber-400/10 text-amber-300'
            : ($heroNeutral ? 'bg-barvelio-surface-muted text-barvelio-muted' : ($dashboard['next_empty_title'] === 'Disponibilidad restante' ? 'bg-emerald-400/10 text-emerald-300' : 'bg-barvelio-gold/10 text-barvelio-gold-soft'));
        $heroBorderTone = $heroWarning || $heroUnavailable
            ? 'border-amber-400/35'
            : ($heroNeutral ? 'border-barvelio-border' : ($dashboard['next_empty_title'] === 'Disponibilidad restante' ? 'border-emerald-400/25' : 'border-barvelio-gold/25'));
        $heroContext = $dashboard['next_empty_title'] === 'Día libre' && $dashboard['schedule']['next_working_date']
            ? 'Hoy no tienes horario de trabajo.'
            : $dashboard['next_context'];
    @endphp
    <section class="dashboard-personal__hero rounded-2xl border {{ $heroBorderTone }} bg-barvelio-surface p-4 sm:p-5" aria-labelledby="next-appointment-heading">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-end">
            <div class="flex min-w-0 flex-1 items-start gap-3">
                <span class="flex h-12 w-12 shrink-0 items-center justify-center rounded-xl {{ $heroTone }}" aria-hidden="true">
                    <x-ui.icon :name="$heroIcon" class="h-8 w-8" />
                </span>
                <div class="min-w-0 flex-1">
                    @if ($dashboard['next'])
                        <p class="text-sm font-semibold text-barvelio-gold-soft">{{ $dashboard['next_label'] }}</p>
                        <h2 id="next-appointment-heading" class="mt-1 break-words text-xl font-bold text-barvelio-ivory sm:text-2xl">{{ $dashboard['next']['customer'] }}</h2>
                        <p class="mt-1 break-words text-base text-barvelio-muted">{{ $dashboard['next']['service'] }}</p>
                        <p class="mt-2 text-sm font-semibold text-barvelio-ivory"><time datetime="{{ $dashboard['date'] }}T{{ $dashboard['next']['start'] }}">{{ $dashboard['next']['start'] }}</time>–{{ $dashboard['next']['end'] }} <span class="font-normal text-barvelio-subtle">· {{ $dashboard['next']['duration'] }} min</span></p>
                        @if ($dashboard['next']['price'] !== null)
                            <p class="mt-2 text-sm text-barvelio-muted">Precio del servicio: {{ $dashboard['next']['price'] }}</p>
                        @endif
                        <p class="mt-2 max-w-3xl text-sm leading-5 text-barvelio-muted">{{ $heroContext }}</p>
                    @else
                        <h2 id="next-appointment-heading" class="text-lg font-bold text-barvelio-ivory sm:text-xl">{{ $dashboard['next_empty_title'] }}</h2>
                        <p class="mt-1 max-w-3xl text-sm leading-5 text-barvelio-muted">{{ $heroContext }}</p>
                    @endif
                </div>
            </div>
            @if ($dashboard['next'])
                <div class="flex shrink-0 flex-wrap items-center gap-2 sm:justify-end">
                    <a href="{{ $dashboard['next']['url'] }}" class="inline-flex min-h-11 items-center rounded-lg border border-barvelio-border px-3 text-sm font-semibold text-barvelio-ivory hover:bg-barvelio-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold">Ver cita</a>
                    @if ($dashboard['next']['can_complete'] && $dashboard['next']['complete_url'])
                        <form method="POST" action="{{ $dashboard['next']['complete_url'] }}">
                            @csrf
                            <button type="submit" class="inline-flex min-h-11 items-center rounded-lg bg-barvelio-gold px-3 text-sm font-semibold text-barvelio-dark hover:bg-barvelio-gold-soft focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold focus-visible:ring-offset-2 focus-visible:ring-offset-barvelio-surface">Completar cita</button>
                        </form>
                    @endif
                </div>
            @endif
        </div>
        @if (! $dashboard['next'] && in_array($dashboard['next_empty_title'], ['Jornada finalizada', 'Día libre'], true) && $dashboard['schedule']['next_working_date'])
            <div class="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-barvelio-border pt-3">
                <div class="flex items-center gap-3">
                    <span class="text-barvelio-gold-soft" aria-hidden="true"><x-ui.icon name="hours" class="h-5 w-5" /></span>
                    <p class="text-sm text-barvelio-muted">Próxima jornada<time datetime="{{ $dashboard['schedule']['next_working_date'] }}" class="mt-0.5 block font-semibold text-barvelio-ivory">{{ $dashboard['schedule']['next_working_day'] }}</time></p>
                </div>
                @if ($dashboard['schedule']['next_working_url'])
                    <a href="{{ $dashboard['schedule']['next_working_url'] }}" class="inline-flex min-h-11 items-center gap-2 rounded-lg border border-barvelio-border px-3 text-sm font-semibold text-barvelio-gold-soft hover:bg-barvelio-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold">Ver agenda <span aria-hidden="true">→</span></a>
                @endif
            </div>
        @endif
    </section>

    @php
        $agendaFinished = in_array($dashboard['next_empty_title'], ['Jornada finalizada', 'Día libre'], true);
    @endphp
    <section class="dashboard-personal__agenda min-w-0 rounded-2xl border border-barvelio-border bg-barvelio-surface" aria-labelledby="personal-agenda-heading">
        <header class="flex flex-wrap items-center justify-between gap-3 border-b border-barvelio-border px-4 py-4 sm:px-5">
            <div class="flex items-center gap-3">
                <span class="text-barvelio-gold-soft" aria-hidden="true"><x-ui.icon name="calendar" class="h-5 w-5" /></span>
                <div>
                    <h2 id="personal-agenda-heading" class="text-base font-bold text-barvelio-ivory sm:text-lg">Mi agenda de hoy</h2>
                    <p class="mt-1 text-sm text-barvelio-subtle">{{ $dashboard['date_label'] }} · {{ count($dashboard['appointments']) }} {{ count($dashboard['appointments']) === 1 ? 'cita' : 'citas' }}</p>
                </div>
            </div>
            @foreach ($dashboard['links'] as $link)
                @if ($link['label'] === 'Agenda')
                    <a href="{{ $agendaFinished && $dashboard['schedule']['next_working_url'] ? $dashboard['schedule']['next_working_url'] : $link['url'] }}" class="inline-flex min-h-11 items-center gap-2 rounded-lg px-1 text-sm font-semibold text-barvelio-gold-soft hover:bg-barvelio-surface-muted sm:px-3 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold">Abrir agenda <span aria-hidden="true">→</span></a>
                @endif
            @endforeach
        </header>
        @if (count($dashboard['appointments']) > 0)
            <ol class="divide-y divide-barvelio-border">
                @foreach ($dashboard['appointments'] as $appointment)
                    <li class="p-3 sm:p-4"><x-dashboard.appointment :appointment="$appointment" :date="$dashboard['date']" :show-price="true" :is-next="$dashboard['next'] && $appointment['id'] === $dashboard['next']['id']" :next-label="$dashboard['next_label']" /></li>
                @endforeach
            </ol>
        @else
            @php
                $agendaDescription = $agendaFinished
                    ? 'Consulta tu agenda para preparar tu próxima jornada.'
                    : 'Consulta tu agenda para revisar tu disponibilidad de hoy.';
                $agendaTitle = $dashboard['next_empty_title'] === 'Jornada finalizada'
                    ? 'Hoy no tuviste citas programadas'
                    : ($dashboard['next_empty_title'] === 'Día libre' ? 'Hoy no tienes citas programadas' : 'Todavía no tienes citas asignadas');
            @endphp
            <x-dashboard.empty icon="empty" :title="$agendaTitle" :description="$agendaDescription" />
        @endif
    </section>

    <section class="dashboard-personal__metrics grid grid-cols-2 gap-3 sm:grid-cols-4" aria-label="Resumen de mi jornada">
        <x-dashboard.metric label="Mis citas" :value="$dashboard['metrics']['total']" context="En mi agenda de hoy" icon="calendar" />
        <x-dashboard.metric label="Completadas" :value="$dashboard['metrics']['completed']" :context="$dashboard['metrics']['progress_total'] > 0 ? 'De '.$dashboard['metrics']['progress_total'].' '.($dashboard['metrics']['progress_total'] === 1 ? 'cita de hoy' : 'citas de hoy') : 'Sin citas activas'" icon="completed" tone="success" :progress="$dashboard['metrics']['progress_total'] > 0 ? round($dashboard['metrics']['completed'] / $dashboard['metrics']['progress_total'] * 100) : null" />
        <x-dashboard.metric label="Ocupación" :value="$dashboard['metrics']['occupancy'] === null ? '—' : $dashboard['metrics']['occupancy'].'%'" :context="$dashboard['metrics']['occupancy'] === null ? 'Disponibilidad no calculable' : ($dashboard['metrics']['available_minutes'] >= 60 ? intdiv($dashboard['metrics']['available_minutes'], 60).' h'.($dashboard['metrics']['available_minutes'] % 60 > 0 ? ' '.($dashboard['metrics']['available_minutes'] % 60).' min' : '').' de jornada' : $dashboard['metrics']['available_minutes'].' min de jornada')" icon="occupancy" tone="info" />
        <x-dashboard.metric label="Mi horario" :value="str_contains($dashboard['schedule']['label'], '–') ? str_replace(':00', '', $dashboard['schedule']['label']).' h' : $dashboard['schedule']['label']" context="Horario de hoy" icon="hours" :compact="true" />
    </section>

    @if ($quickActions->isNotEmpty())
        <nav class="dashboard-personal__links" aria-label="Accesos de mi trabajo">
            <h2 class="text-base font-semibold text-barvelio-ivory">Accesos rápidos</h2>
            <ul class="mt-3 grid gap-3">
                @foreach ($quickActions as $link)
                    <li>
                        <a href="{{ $link['url'] }}" class="flex min-h-14 items-center gap-3 rounded-xl border border-barvelio-border bg-barvelio-surface px-4 text-sm font-semibold text-barvelio-muted transition hover:border-barvelio-gold/40 hover:text-barvelio-ivory focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold">
                            <span class="text-barvelio-gold-soft" aria-hidden="true"><x-ui.icon name="calendar" class="h-5 w-5" /></span>
                            <span class="min-w-0 flex-1 py-3">{{ $link['label'] }}<span class="mt-1 block text-sm font-normal text-barvelio-muted">{{ $dashboard['schedule']['next_working_day'] }}</span></span><span aria-hidden="true">→</span>
                        </a>
                    </li>
                @endforeach
            </ul>
        </nav>
    @endif
</div>
