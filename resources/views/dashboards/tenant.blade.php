<x-tenant-layout :barbershop="$barbershop" :role-label="$roleLabel" :can-manage-members="$canManageMembers" :personal-dashboard="$dashboard['can_switch'] && $dashboard['mode'] === 'personal'">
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

        <div data-dashboard-content data-tenant="{{ $barbershop->slug }}" data-mode="{{ $dashboard['mode'] }}" x-bind:aria-busy="loading ? 'true' : 'false'">
            @if ($dashboard['mode'] === 'business')
                @include('dashboards.business', ['barbershop' => $barbershop, 'dashboard' => $dashboard])
            @else
                @include('dashboards.personal', ['barbershop' => $barbershop, 'dashboard' => $dashboard])
            @endif
        </div>
    </div>
</x-tenant-layout>
