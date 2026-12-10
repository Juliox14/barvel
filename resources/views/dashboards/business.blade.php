<div class="mx-auto max-w-[1600px] space-y-5 sm:space-y-6">
    <header class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div class="min-w-0">
            <p class="text-sm font-medium text-barvelio-muted">{{ $dashboard['date_label'] }} · {{ $dashboard['now_label'] }}</p>
            <h1 class="mt-1 text-2xl font-bold tracking-[-0.03em] text-barvelio-ivory sm:text-3xl">Resumen del negocio</h1>
            <p class="mt-1 text-sm text-barvelio-muted">{{ $barbershop->name }} <span class="text-barvelio-subtle">· {{ $dashboard['schedule']['state_label'] }}</span></p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            @if ($dashboard['can_switch'])
                <nav class="flex rounded-lg border border-barvelio-border p-1" aria-label="Cambiar vista del dashboard">
                    <a href="{{ route('tenant.dashboard', ['barbershop' => $barbershop, 'view' => 'business']) }}" aria-current="page" class="rounded-md bg-barvelio-gold/10 px-3 py-2 text-sm font-semibold text-barvelio-gold-soft">Mi negocio</a>
                    <a href="{{ route('tenant.dashboard', ['barbershop' => $barbershop, 'view' => 'personal']) }}" class="rounded-md px-3 py-2 text-sm font-medium text-barvelio-muted hover:text-barvelio-ivory focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold">Mi jornada</a>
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

    <section class="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-5" aria-label="Indicadores operativos">
        <x-dashboard.metric label="Citas de hoy" :value="$dashboard['metrics']['total']" context="Agenda de hoy" icon="calendar" />
        <x-dashboard.metric label="Completadas" :value="$dashboard['metrics']['completed']" context="Citas atendidas" icon="completed" tone="success" />
        <x-dashboard.metric label="Por atender" :value="$dashboard['metrics']['remaining']" context="Próximas o en horario" icon="pending" tone="warning" />
        <x-dashboard.metric label="Ocupación" :value="$dashboard['metrics']['occupancy'] === null ? '—' : $dashboard['metrics']['occupancy'].'%'" :context="$dashboard['metrics']['occupancy'] === null ? 'Disponibilidad no calculable' : ($dashboard['metrics']['available_minutes'] >= 60 ? intdiv($dashboard['metrics']['available_minutes'], 60).' h'.($dashboard['metrics']['available_minutes'] % 60 > 0 ? ' '.($dashboard['metrics']['available_minutes'] % 60).' min' : '').' de capacidad' : $dashboard['metrics']['available_minutes'].' min de capacidad')" icon="occupancy" tone="info" />
        <x-dashboard.metric class="col-span-2 sm:col-span-1" label="Equipo de hoy" :value="$dashboard['metrics']['working_barbers']" context="Barberos con jornada" icon="team" />
        @if ($dashboard['classification']['current'] + $dashboard['classification']['stale'] + $dashboard['classification']['cancelled'] + $dashboard['classification']['no_show'] > 0)
            <p class="col-span-full text-sm leading-6 text-barvelio-muted">Desglose de hoy: {{ $dashboard['classification']['upcoming'] }} futuras, {{ $dashboard['classification']['current'] }} en horario, {{ $dashboard['classification']['completed'] }} completadas, {{ $dashboard['classification']['stale'] }} sin actualizar, {{ $dashboard['classification']['cancelled'] }} canceladas y {{ $dashboard['classification']['no_show'] }} sin asistencia.</p>
        @endif
    </section>

    @if (count($dashboard['attention']) > 0)
        @php
            $attentionCount = array_sum(array_column($dashboard['attention'], 'count'));
        @endphp
        <section class="rounded-xl border border-amber-400/30 bg-amber-400/5 px-4 py-3 sm:px-5" aria-labelledby="business-attention-heading">
            <div class="flex items-start gap-3">
                <span class="mt-0.5 shrink-0 text-amber-300" aria-hidden="true"><x-ui.icon name="alert" class="h-5 w-5" /></span>
                <div class="min-w-0 flex-1">
                    <h2 id="business-attention-heading" class="font-semibold text-barvelio-ivory">Requiere atención <span class="text-sm font-medium text-amber-200">({{ $attentionCount }})</span></h2>
                    <ul class="mt-1 divide-y divide-amber-200/10">
                        @foreach ($dashboard['attention'] as $item)
                            <li><a href="{{ $item['url'] }}" class="flex min-h-11 items-center justify-between gap-3 py-1 text-sm text-barvelio-muted hover:text-barvelio-ivory focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold"><span class="flex min-w-0 items-center gap-2"><span class="shrink-0 text-amber-200" aria-hidden="true"><x-ui.icon :name="$item['kind'] === 'stale' ? 'stale' : ($item['kind'] === 'availability' ? 'availability' : 'alert')" class="h-4 w-4" /></span><span>{{ $item['label'] }} <span class="text-barvelio-subtle">({{ $item['count'] }})</span></span></span><span class="shrink-0 font-semibold text-amber-200">Revisar <span aria-hidden="true">→</span></span></a></li>
                        @endforeach
                    </ul>
                </div>
            </div>
        </section>
    @endif

    <div class="grid items-start gap-5 xl:grid-cols-[minmax(0,1.65fr)_minmax(18rem,0.9fr)]">
        <section class="min-w-0 rounded-2xl border border-barvelio-border bg-barvelio-surface" aria-labelledby="business-appointments-heading">
            <header class="flex flex-wrap items-center justify-between gap-3 border-b border-barvelio-border px-4 py-4 sm:px-5">
                <div class="flex items-center gap-3">
                    <span class="text-barvelio-gold-soft" aria-hidden="true"><x-ui.icon name="calendar" class="h-5 w-5" /></span>
                    <div>
                        <h2 id="business-appointments-heading" class="text-base font-bold text-barvelio-ivory sm:text-lg">Próximas citas</h2>
                        <p class="mt-1 text-sm text-barvelio-subtle">{{ $dashboard['date_label'] }}</p>
                    </div>
                </div>
                <a href="{{ route('tenant.appointments.index', ['barbershop' => $barbershop, 'date' => $dashboard['date']]) }}" class="inline-flex min-h-11 items-center gap-2 rounded-lg px-3 text-sm font-semibold text-barvelio-gold-soft hover:bg-barvelio-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold">Ver agenda <span aria-hidden="true">→</span></a>
            </header>
            @if (count($dashboard['appointments']) > 0)
                <ol class="divide-y divide-barvelio-border">
                    @foreach ($dashboard['appointments'] as $appointment)
                        <li class="p-3 sm:p-4"><x-dashboard.appointment :appointment="$appointment" :date="$dashboard['date']" :show-barber="true" /></li>
                    @endforeach
                </ol>
            @else
                @php
                    $beforeBusinessHours = $dashboard['schedule']['state'] === 'outside_hours'
                        && str_contains($dashboard['schedule']['label'], '–')
                        && $dashboard['now_label'] < substr($dashboard['schedule']['label'], 0, 5);
                    $emptyTitle = $beforeBusinessHours ? 'La jornada aún no comienza' : 'No quedan citas para hoy';
                    $emptyDescription = $beforeBusinessHours
                        ? 'La jornada comienza a las '.substr($dashboard['schedule']['label'], 0, 5).'. Consulta la programación de los próximos días.'
                        : 'Consulta la programación de los próximos días.';
                @endphp
                <x-dashboard.empty icon="empty" :title="$emptyTitle" :description="$emptyDescription" :action-url="$dashboard['tomorrow_url']" action-label="Ver agenda de mañana" />
            @endif
        </section>

        <section class="min-w-0 rounded-2xl border border-barvelio-border bg-barvelio-surface" aria-labelledby="business-team-heading">
            <header class="flex items-center justify-between gap-3 border-b border-barvelio-border px-4 py-4 sm:px-5">
                <div class="flex items-center gap-3">
                    <span class="text-barvelio-gold-soft" aria-hidden="true"><x-ui.icon name="team" class="h-5 w-5" /></span>
                    <div>
                        <h2 id="business-team-heading" class="text-lg font-bold text-barvelio-ivory">Equipo de hoy</h2>
                        <p class="mt-1 text-sm text-barvelio-subtle">Disponibilidad operativa</p>
                    </div>
                </div>
                @foreach ($dashboard['links'] as $link)
                    @if ($link['label'] === 'Equipo')
                        <a href="{{ $link['url'] }}" class="inline-flex min-h-11 items-center text-sm font-semibold text-barvelio-gold-soft focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold">Gestionar</a>
                    @endif
                @endforeach
            </header>
            @if (count($dashboard['team']) > 0)
                <ul class="divide-y divide-barvelio-border">
                    @foreach ($dashboard['team'] as $member)
                        @php
                            $stateTone = match ($member['state_label']) {
                                'Disponible' => 'bg-emerald-400',
                                'Cita en horario' => 'bg-barvelio-gold',
                                'Horario sin configurar', 'Horario del negocio sin configurar' => 'bg-amber-300',
                                default => 'bg-barvelio-subtle',
                            };
                        @endphp
                        <li class="flex min-w-0 items-center gap-3 px-4 py-3 sm:px-5">
                            @if ($member['avatar'])
                                <img src="{{ $member['avatar'] }}" alt="" class="h-10 w-10 shrink-0 rounded-full object-cover">
                            @else
                                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full border border-barvelio-border bg-barvelio-surface-muted text-sm font-semibold text-barvelio-gold-soft" aria-hidden="true">{{ str($member['name'])->substr(0, 1)->upper() }}</span>
                            @endif
                            <div class="min-w-0 flex-1">
                                <p class="break-words text-sm font-semibold text-barvelio-ivory">{{ $member['name'] }}</p>
                                <p class="mt-1 break-words text-sm text-barvelio-subtle">{{ $member['schedule'] }}</p>
                            </div>
                            <span class="inline-flex max-w-36 items-center justify-end gap-2 text-right text-sm font-medium text-barvelio-muted"><span class="h-2 w-2 shrink-0 rounded-full {{ $stateTone }}" aria-hidden="true"></span>{{ $member['state_label'] }}</span>
                        </li>
                    @endforeach
                </ul>
            @else
                <x-dashboard.empty icon="team" title="Sin jornadas hoy" description="No hay barberos con jornada hoy." />
            @endif
        </section>
    </div>
</div>
