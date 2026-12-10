<x-tenant-layout :barbershop="$barbershop" :role-label="$roleLabel" active-page="barber-availability" :can-manage-members="$canManageMembers">
    <div class="weekly-availability mx-auto max-w-7xl space-y-6" x-data="weeklyAvailability(@js($weekly), @js($personalRoutes['partial'] ?? route('tenant.barber-availability.partial', $barbershop)))">
        <div class="bh-notifications" aria-live="polite">
            <template x-if="message"><x-ui.alert title="Operación exitosa"><span x-text="message"></span></x-ui.alert></template>
            <template x-if="error"><x-ui.alert type="error" title="No se pudo guardar"><span x-text="error"></span><a x-show="stale" href="{{ $personalRoutes['index'] ?? route('tenant.barber-availability.index', $barbershop) }}" class="ml-2 underline">Recargar semana</a></x-ui.alert></template>
        </div>
        <header class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
            <div>
                <h1 class="text-2xl font-bold tracking-[-0.03em] text-barvelio-ivory sm:text-3xl">{{ $personalSpace ? 'Mi disponibilidad' : 'Horarios del equipo' }}</h1>
                <p class="mt-1 text-sm leading-6 text-barvelio-subtle">{{ $personalSpace ? 'Configura tu horario recurrente dentro de los horarios del negocio.' : 'Disponibilidad de '.$barbershop->name.' · Configura una semana que se repite.' }}</p>
            </div>
            @unless ($personalSpace)
            <a class="w-fit text-sm text-barvelio-gold underline-offset-4 hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-barvelio-gold" href="{{ route('tenant.business-hours.index', $barbershop) }}">Ver horarios de apertura</a>
            @endunless
        </header>

        <div class="grid {{ $personalSpace ? 'grid-cols-2' : 'grid-cols-3' }} gap-2 sm:gap-4" aria-label="Resumen semanal">
            @unless ($personalSpace)
            <div class="bh-surface p-3 sm:p-5"><p class="text-xs text-barvelio-muted sm:text-sm">Barberos activos</p><p class="mt-2 text-2xl font-semibold tabular-nums text-barvelio-ivory" x-text="barbers.length">{{ count($weekly['barbers']) }}</p></div>
            @endunless
            <div class="bh-surface p-3 sm:p-5"><p class="text-xs text-barvelio-muted sm:text-sm">Días de apertura</p><p class="mt-2 text-2xl font-semibold tabular-nums text-barvelio-ivory" x-text="days.length">{{ count($weekly['days']) }}</p></div>
            <div class="bh-surface p-3 sm:p-5"><p class="text-xs text-barvelio-muted sm:text-sm">Horas semanales</p><p class="mt-2 text-2xl font-semibold tabular-nums text-barvelio-gold"><span x-text="totalHours"></span><span class="text-sm font-normal"> h</span></p></div>
        </div>

        <noscript><p class="bh-surface p-4 text-barvelio-gold">Activa JavaScript para configurar y guardar los horarios.</p></noscript>
        @if ($weekly['barbers'] === [])
            <section class="bh-surface p-8 text-center"><h2 class="font-semibold text-barvelio-ivory">Tu equipo todavía no tiene barberos activos</h2><p class="mt-2 text-sm text-barvelio-muted">Activa un barbero para configurar sus horarios semanales.</p><a class="weekly-button mt-5" href="{{ route('tenant.barbers.index', $barbershop) }}">Ver barberos</a></section>
        @elseif ($weekly['days'] === [])
            <section class="bh-surface p-8 text-center"><h2 class="font-semibold text-barvelio-ivory">La barbería todavía no tiene días de apertura</h2><p class="mt-2 text-sm text-barvelio-muted">Los días disponibles aparecerán cuando se configuren los horarios del negocio.</p>@unless ($personalSpace)<a class="weekly-button mt-5" href="{{ route('tenant.business-hours.index', $barbershop) }}">Configurar apertura</a>@endunless</section>
        @else
            <section aria-labelledby="availability-heading" class="space-y-4">
                <header class="flex flex-col gap-3 xl:flex-row xl:items-center xl:justify-between">
                    <div><h2 id="availability-heading" class="text-lg font-semibold text-barvelio-ivory">Disponibilidad semanal</h2><p class="mt-1 text-sm text-barvelio-subtle">Selecciona un día para editarlo o abre las acciones de la semana.</p></div>
                </header>

                <div class="weekly-matrix hidden lg:block" tabindex="0" role="region" aria-label="Matriz semanal; desplázate para ver todos los días y barberos">
                    <table class="w-full border-separate border-spacing-0 text-left">
                        <caption class="sr-only">Disponibilidad recurrente de los barberos activos en los días de apertura</caption>
                        <thead><tr>
                            <th scope="col" class="weekly-barber-heading">Barbero <span class="mt-1 block text-xs font-normal text-barvelio-subtle">Semana recurrente</span></th>
                            @foreach ($weekly['days'] as $day)
                                <th scope="col" class="weekly-day-heading"><span>{{ $day['label'] }}</span><span class="mt-1 block whitespace-nowrap text-xs font-normal tabular-nums text-barvelio-subtle">{{ $day['opens_at'] }} – {{ $day['closes_at'] }}</span></th>
                            @endforeach
                        </tr></thead>
                        <tbody>
                            @foreach ($weekly['barbers'] as $barberIndex => $barber)
                                <tr>
                                    <th scope="row" class="weekly-barber">
                                        <div class="flex items-center gap-3"><span class="bh-user-avatar" aria-hidden="true">{{ $barber['initials'] }}</span><div class="min-w-0 flex-1"><span class="block break-words text-sm font-semibold text-barvelio-ivory">{{ $barber['name'] }}</span><span class="mt-1 block text-xs font-normal text-barvelio-subtle"><span x-text="hours(barbers[{{ $barberIndex }}])"></span> h · <span x-text="workdays(barbers[{{ $barberIndex }}])"></span> días</span></div>
                                            <x-dropdown align="right" width="w-56"><x-slot:trigger><button type="button" class="weekly-menu-trigger" :disabled="saving || stale" x-on:click="positionMenu($el)" x-on:scroll.window.capture="if (open) positionMenu($el)" x-on:resize.window="open = false" x-on:keydown.escape.window="open = false" aria-label="Acciones de {{ $barber['name'] }}">⋯</button></x-slot:trigger><x-slot:content><div class="grid gap-1 p-1"><button type="button" class="weekly-menu-item" data-slide-over-trigger x-on:click="openEditor({{ $barber['id'] }}); $dispatch('form-slide-over-open', { id: 'availability-editor' })">Editar semana</button><button type="button" class="weekly-menu-item" data-slide-over-trigger x-on:click="openEditor({{ $barber['id'] }}, null, 'opening'); $dispatch('form-slide-over-open', { id: 'availability-editor' })">Usar horario de apertura</button>@unless ($personalSpace)<button type="button" class="weekly-menu-item" data-slide-over-trigger x-on:click="copyTo = ['{{ $barber['id'] }}']; copyFrom = ''; copyWarning = ''; $dispatch('form-slide-over-open', { id: 'availability-copy' })">Copiar horario de otro barbero</button>@endunless<button type="button" class="weekly-menu-item" data-slide-over-trigger x-on:click="openEditor({{ $barber['id'] }}, null, 'off'); $dispatch('form-slide-over-open', { id: 'availability-editor' })">Establecer días libres</button></div></x-slot:content></x-dropdown>
                                        </div>
                                    </th>
                                    @foreach ($weekly['days'] as $dayIndex => $day)
                                        <td class="weekly-day"><x-weekly-availability-cell :barber-index="$barberIndex" :day-index="$dayIndex" :barber-name="$barber['name']" :day-label="$day['label']" /></td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                        @unless ($personalSpace)
                        <tfoot><tr class="weekly-coverage-row"><th scope="row" class="weekly-barber">Cobertura</th>
                            @foreach ($weekly['days'] as $day)
                                <td class="weekly-coverage-cell"><span class="block font-semibold" x-text="coverage({{ $day['weekday'] }}).barbers + ' barberos · ' + coverage({{ $day['weekday'] }}).hours + ' h'"></span><span x-cloak x-show="coverage({{ $day['weekday'] }}).barbers === 0" class="mt-1 block text-xs text-amber-300">Sin cobertura en día de apertura</span></td>
                            @endforeach
                        </tr></tfoot>
                        @endunless
                    </table>
                </div>

                <div class="space-y-4 lg:hidden" aria-label="Horarios por barbero">
                    @foreach ($weekly['barbers'] as $barberIndex => $barber)
                        <section class="bh-surface overflow-hidden" aria-labelledby="weekly-barber-{{ $barber['id'] }}">
                            <header class="flex items-center gap-3 border-b border-barvelio-border p-4"><span class="bh-user-avatar" aria-hidden="true">{{ $barber['initials'] }}</span><div class="min-w-0 flex-1"><h3 id="weekly-barber-{{ $barber['id'] }}" class="break-words font-semibold text-barvelio-ivory">{{ $barber['name'] }}</h3><p class="mt-1 text-xs text-barvelio-subtle"><span x-text="workdays(barbers[{{ $barberIndex }}])"></span> días de trabajo</p></div><p class="shrink-0 font-semibold tabular-nums text-barvelio-gold"><span x-text="hours(barbers[{{ $barberIndex }}])"></span> <span class="text-xs font-normal">h / sem.</span></p><x-dropdown align="right" width="w-56"><x-slot:trigger><button type="button" class="weekly-menu-trigger" :disabled="saving || stale" x-on:click="positionMenu($el)" x-on:scroll.window.capture="if (open) positionMenu($el)" x-on:resize.window="open = false" x-on:keydown.escape.window="open = false" aria-label="Acciones de {{ $barber['name'] }}">⋯</button></x-slot:trigger><x-slot:content><div class="grid gap-1 p-1"><button type="button" class="weekly-menu-item" data-slide-over-trigger x-on:click="openEditor({{ $barber['id'] }}); $dispatch('form-slide-over-open', { id: 'availability-editor' })">Editar semana</button><button type="button" class="weekly-menu-item" data-slide-over-trigger x-on:click="openEditor({{ $barber['id'] }}, null, 'opening'); $dispatch('form-slide-over-open', { id: 'availability-editor' })">Usar horario de apertura</button>@unless ($personalSpace)<button type="button" class="weekly-menu-item" data-slide-over-trigger x-on:click="copyTo = ['{{ $barber['id'] }}']; copyFrom = ''; copyWarning = ''; $dispatch('form-slide-over-open', { id: 'availability-copy' })">Copiar horario de otro barbero</button>@endunless<button type="button" class="weekly-menu-item" data-slide-over-trigger x-on:click="openEditor({{ $barber['id'] }}, null, 'off'); $dispatch('form-slide-over-open', { id: 'availability-editor' })">Establecer días libres</button></div></x-slot:content></x-dropdown></header>
                            <dl class="divide-y divide-barvelio-border px-4">
                                @foreach ($weekly['days'] as $dayIndex => $day)
                                    <div class="grid grid-cols-[minmax(0,1fr)_minmax(0,1fr)] items-center gap-3 py-3"><dt class="text-sm text-barvelio-ivory">{{ $day['label'] }}<span class="mt-1 block text-xs tabular-nums text-barvelio-subtle">{{ $day['opens_at'] }} – {{ $day['closes_at'] }}</span></dt><dd><x-weekly-availability-cell :barber-index="$barberIndex" :day-index="$dayIndex" :barber-name="$barber['name']" :day-label="$day['label']" /></dd></div>
                                @endforeach
                            </dl>
                        </section>
                    @endforeach
                    @unless ($personalSpace)
                    <section class="bh-surface p-4" aria-label="Cobertura semanal"><h3 class="mb-3 text-sm font-semibold text-barvelio-ivory">Cobertura por día</h3><ul class="grid grid-cols-2 gap-3 sm:grid-cols-3">@foreach ($weekly['days'] as $day)<li class="rounded-lg border border-barvelio-border p-3 text-xs"><span class="block font-semibold text-barvelio-ivory">{{ $day['label'] }}</span><span class="mt-1 block text-barvelio-muted" x-text="coverage({{ $day['weekday'] }}).barbers + ' barberos · ' + coverage({{ $day['weekday'] }}).hours + ' h'"></span><span x-cloak x-show="coverage({{ $day['weekday'] }}).barbers === 0" class="mt-1 block text-amber-300">Sin cobertura en día de apertura</span></li>@endforeach</ul></section>
                    @endunless
                </div>

                <div class="flex flex-wrap items-center gap-x-5 gap-y-2 text-xs text-barvelio-muted" aria-label="Estados de disponibilidad">
                    <span class="inline-flex items-center gap-2"><span class="h-2 w-2 rounded-full bg-barvelio-gold" aria-hidden="true"></span>Disponible</span><span class="inline-flex items-center gap-2"><span class="h-2 w-2 rounded-full bg-barvelio-subtle" aria-hidden="true"></span>Día libre</span><span class="inline-flex items-center gap-2"><span class="h-2 w-2 rounded-full border border-dashed border-barvelio-gold" aria-hidden="true"></span>Sin configurar</span><span>Los días cerrados no se muestran.</span>
                </div>
            </section>
        @endif

        <x-form-slide-over id="availability-editor" title="Editar horario" description="Selecciona los días y guarda este horario directamente.">
            <template x-if="editingBarber"><div class="space-y-6" x-show="!confirmation">
                <p class="font-semibold text-barvelio-gold" x-text="editingBarber.name"></p>
                <p x-show="copyWarning" role="status" class="rounded-lg border border-amber-400/30 bg-amber-400/5 p-3 text-sm text-amber-200" x-text="copyWarning"></p>
                <fieldset><legend class="mb-3 text-sm font-medium text-barvelio-ivory">Días a editar (<span x-text="targets.length"></span> seleccionados)</legend><div class="grid grid-cols-2 gap-2"><template x-for="day in days" :key="day.weekday"><label class="weekly-choice"><input type="checkbox" :value="day.weekday" :checked="targets.includes(day.weekday)" x-on:change="toggleDay(day.weekday, $event.target.checked)"><span><span class="block text-sm" x-text="day.label"></span><span class="block text-xs text-barvelio-subtle" x-text="day.opens_at + ' – ' + day.closes_at"></span></span></label></template></div><button type="button" class="mt-3 min-h-11 text-sm text-barvelio-gold underline-offset-4 hover:underline" x-on:click="selectAllDays()" x-text="targets.length === days.length ? 'Deseleccionar todos' : 'Seleccionar todos'">Seleccionar todos</button></fieldset>
                <fieldset><legend class="mb-3 text-sm font-medium text-barvelio-ivory">Disponibilidad</legend><div class="grid grid-cols-2 gap-2"><label class="weekly-choice"><input type="radio" value="available" x-model="draft.status" x-on:change="useOpeningHours = false; draftRows = null"><span>Disponible</span></label><label class="weekly-choice"><input type="radio" value="off" x-model="draft.status" x-on:change="useOpeningHours = false; draftRows = null"><span>Día libre</span></label></div></fieldset>
                <div x-show="draft.status === 'available'" class="space-y-3"><div class="grid grid-cols-2 gap-3"><label class="text-sm text-barvelio-muted" for="weekly-start">Entrada<input id="weekly-start" type="text" inputmode="numeric" autocomplete="off" maxlength="5" pattern="([01][0-9]|2[0-3]):[0-5][0-9]" placeholder="09:00" lang="en-GB" class="weekly-input mt-2" x-model="draft.starts_at" x-on:input="useOpeningHours = false; draftRows = null"></label><label class="text-sm text-barvelio-muted" for="weekly-end">Salida<input id="weekly-end" type="text" inputmode="numeric" autocomplete="off" maxlength="5" pattern="([01][0-9]|2[0-3]):[0-5][0-9]" placeholder="18:00" lang="en-GB" class="weekly-input mt-2" x-model="draft.ends_at" x-on:input="useOpeningHours = false; draftRows = null"></label></div><div class="rounded-lg border border-barvelio-border p-3 text-xs text-barvelio-subtle"><p class="mb-2 font-medium text-barvelio-ivory">Límites de apertura por día</p><ul class="grid grid-cols-2 gap-x-3 gap-y-1"><template x-for="weekday in targets" :key="weekday"><li x-text="day(weekday).label + ': ' + day(weekday).opens_at + ' – ' + day(weekday).closes_at"></li></template></ul></div><button type="button" class="min-h-11 text-sm text-barvelio-gold underline-offset-4 hover:underline" x-on:click="useSelectedOpeningHours()">Usar horario de apertura</button></div>
                <div x-show="useOpeningHours || draftRows" class="rounded-lg border border-barvelio-border p-3 text-sm">
                    <p class="mb-2 font-medium text-barvelio-ivory">Horarios que se guardarán</p>
                    <ul class="space-y-2"><template x-for="row in selectedRows()" :key="row.weekday"><li class="flex flex-wrap justify-between gap-x-3 gap-y-1"><span class="text-barvelio-muted" x-text="day(row.weekday).label"></span><span class="tabular-nums text-barvelio-gold" x-text="label(row)"></span></li></template></ul>
                    <p class="mt-3 text-xs text-barvelio-subtle">Para aplicar un mismo horario a todos los días seleccionados, modifica la entrada, la salida o la disponibilidad.</p>
                </div>
                <p x-show="editorError" role="alert" class="text-sm text-red-300" x-text="editorError"></p>
            </div></template>
            <section x-show="confirmation" aria-label="Hay citas fuera del nuevo horario" class="space-y-4">
                <h3 class="font-semibold text-barvelio-gold">Hay citas fuera del nuevo horario</h3>
                <p class="text-sm text-barvelio-muted">Revisa estas citas antes de confirmar. Ninguna se cancelará ni se reprogramará automáticamente.</p>
            <p class="mb-4 text-sm text-barvelio-muted">Si guardas, estas citas se conservarán y deberás coordinarlas desde la agenda.</p><ul class="divide-y divide-barvelio-border"><template x-for="appointment in conflicts" :key="appointment.id"><li class="py-4"><p class="text-sm font-semibold text-barvelio-ivory" x-text="appointment.barber + ' · ' + appointment.date"></p><p class="mt-1 text-sm tabular-nums text-barvelio-gold" x-text="appointment.starts_at + ' – ' + appointment.ends_at"></p><p class="mt-1 text-sm text-barvelio-muted" x-text="appointment.customer"></p></li></template></ul><p role="alert" x-show="error" class="mt-4 text-sm text-red-300" x-text="error"></p>

            </section>
            <x-slot:footer>
                <button type="button" class="weekly-button" :disabled="saving" x-on:click="if (confirmation) { confirmation = null; conflicts = []; error = ''; editorError = ''; } else { hidePanel(); }" x-text="confirmation ? 'Volver a revisar' : 'Volver'">Volver</button>
                <button type="button" class="weekly-button weekly-button--primary" :disabled="saving || stale || !targets.length" x-on:click="saveSelected(Boolean(confirmation))" x-text="saving ? 'Guardando…' : (confirmation ? 'Guardar y conservar las citas' : (targets.length === 1 ? 'Guardar horario' : 'Guardar ' + targets.length + ' días'))">Guardar horario</button>
            </x-slot:footer>
        </x-form-slide-over>

        @unless ($personalSpace)
        <x-form-slide-over id="availability-copy" title="Copiar horario de otro barbero" description="Copia los días configurados al barbero elegido. Los días sin configurar se omiten.">
            <div class="space-y-6"><label for="weekly-copy-source" class="block text-sm text-barvelio-muted">Copiar de</label><select id="weekly-copy-source" class="weekly-input mt-2" x-model="copyFrom" x-on:change="copyWarning = ''"><option value="">Selecciona un barbero</option><template x-for="barber in barbers.filter(item => item.id !== Number(copyTo[0]))" :key="barber.id"><option :value="barber.id" x-text="barber.name"></option></template></select><p x-show="copyFrom && copyPendingCount()" role="status" class="text-sm text-amber-300" x-text="copyPendingCount() + (copyPendingCount() === 1 ? ' día sin configurar será omitido.' : ' días sin configurar serán omitidos.')"></p><p class="text-sm text-barvelio-subtle">Solo se modificará el horario de este barbero. Los días pendientes del origen no reemplazarán la configuración existente.</p><p x-show="copyWarning" role="status" class="text-sm text-amber-300" x-text="copyWarning"></p><p x-show="error" role="alert" class="text-sm text-red-300" x-text="error"></p></div>
            <x-slot:footer><button type="button" class="weekly-button" x-on:click="hidePanel()">Volver</button><button type="button" class="weekly-button weekly-button--primary" :disabled="saving || stale || !copyFrom || !copyableDays().length" x-on:click="if (copyWeek()) hidePanel()">Copiar horarios</button></x-slot:footer>
        </x-form-slide-over>
        @endunless
    </div>
</x-tenant-layout>
