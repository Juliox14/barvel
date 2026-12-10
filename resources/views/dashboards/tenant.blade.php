<x-tenant-layout :barbershop="$barbershop" :role-label="$roleLabel" :can-manage-members="$canManageMembers">
    <div x-data="dashboardRefresh($el)" class="dashboard-root mx-auto max-w-[1600px] space-y-3">
        <p x-show="status && ! loading" x-cloak x-text="status" x-bind:class="status.startsWith('No se pudo actualizar.') ? 'text-red-300' : 'text-barvelio-muted'" role="status" aria-live="polite" class="text-sm"></p>
        <div x-show="loading" x-cloak role="status" aria-live="polite" class="rounded-lg border border-barvelio-border bg-barvelio-surface px-3 py-2.5 text-sm text-barvelio-muted">
            <span class="sr-only">Actualizando la jornada. El contenido actual sigue disponible.</span>
            <div class="grid grid-cols-3 gap-2" aria-hidden="true">
                <span class="h-8 animate-pulse rounded-md bg-barvelio-surface-muted"></span>
                <span class="h-8 animate-pulse rounded-md bg-barvelio-surface-muted"></span>
                <span class="h-8 animate-pulse rounded-md bg-barvelio-surface-muted"></span>
            </div>
            <p class="mt-2">Actualizando la jornada… El contenido actual sigue disponible.</p>
        </div>

        <div class="space-y-5" data-dashboard-content data-tenant="{{ $barbershop->slug }}" data-mode="{{ $businessDashboard && $personalDashboard ? 'combined' : ($businessDashboard ? 'business' : 'personal') }}" x-bind:aria-busy="loading ? 'true' : 'false'">
            @if ($businessDashboard && $personalDashboard)
                <section class="rounded-xl border border-barvelio-border bg-barvelio-surface p-4 sm:p-5" aria-labelledby="business-overview-heading">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h2 id="business-overview-heading" class="font-bold text-barvelio-ivory">Resumen del negocio</h2>
                            <p class="text-sm text-barvelio-muted">{{ $businessDashboard['date_label'] }}</p>
                        </div>
                        @if ($businessDashboard['tomorrow_url'])
                            <x-ui.nav-link :href="route('tenant.appointments.index', $barbershop)">Agenda general</x-ui.nav-link>
                        @endif
                    </div>
                    <dl class="mt-4 grid grid-cols-2 gap-3 border-t border-barvelio-border pt-3 sm:grid-cols-3">
                        @foreach (['total' => 'Citas del negocio', 'remaining' => 'Por atender', 'working_barbers' => 'Barberos con jornada'] as $key => $label)
                            <div>
                                <dt class="text-sm text-barvelio-muted">{{ $label }}</dt>
                                <dd class="text-xl font-bold tabular-nums text-barvelio-ivory">{{ $businessDashboard['metrics'][$key] }}</dd>
                            </div>
                        @endforeach
                    </dl>
                </section>
            @elseif ($businessDashboard)
                @include('dashboards.business', ['dashboard' => $businessDashboard])
            @endif

            @if ($personalDashboard)
                @include('dashboards.personal', ['dashboard' => $personalDashboard])
            @endif
        </div>
    </div>
</x-tenant-layout>
