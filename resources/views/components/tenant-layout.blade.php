@props(['barbershop', 'roleLabel', 'activePage' => 'dashboard', 'canManageMembers' => false, 'canManageBranding' => false, 'canViewCustomers' => false, 'personalDashboard' => false])

@php
    $personalNavigation = $personalDashboard || request()->routeIs('tenant.personal.*')
        || ($isManagerBarber && request()->routeIs('tenant.barber-services.self.edit', 'tenant.google-calendar.show'));
    $homeUrl = route('tenant.dashboard', $personalNavigation ? ['barbershop' => $barbershop, 'view' => 'personal'] : ['barbershop' => $barbershop]);
    $showGoogleCalendarConnectionButton = $canConnectGoogleCalendar && ! ($canManageMembers && $isManagerBarber);
    $googleCalendarConnected = $googleCalendarConnection?->connected_at !== null;
    $googleCalendarButtonLabel = $googleCalendarConnected
        ? 'Google Calendar conectado'
        : 'Conectar Google Calendar';
@endphp

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-app-name="{{ config('app.name', 'Barvel') }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <meta name="theme-color" content="#0C0B09">
        <link rel="manifest" href="/manifest.webmanifest">
        <link rel="apple-touch-icon" href="/icons/barberhub-180.png">
        <title>{{ $barbershop->name }} · {{ config('app.name', 'Barvel') }}</title>
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600,700,800&display=swap" rel="stylesheet">
        @vite(['resources/css/app.css', 'resources/js/app.js', 'resources/js/pwa.js'])
    </head>
    <body class="bh-app font-sans antialiased">
        <div x-data="{ menuOpen: false, sidebarCollapsed: localStorage.getItem('bh-sidebar-collapsed') === 'true' }" x-on:keydown.escape.window="if (menuOpen && window.matchMedia('(max-width: 1023px)').matches && !Array.from(document.querySelectorAll('[role=dialog][aria-modal=true], dialog[open]')).some(dialog => dialog.getClientRects().length > 0)) { menuOpen = false; $nextTick(() => $refs.mobileMenuTrigger?.focus()); }" :class="sidebarCollapsed ? 'lg:!grid-cols-[5.5rem_minmax(0,1fr)]' : ''" class="min-h-screen lg:grid lg:grid-cols-[250px_minmax(0,1fr)] lg:transition-[grid-template-columns] lg:duration-300 lg:ease-[cubic-bezier(0.16,1,0.3,1)]">
            <aside
                class="bh-sidebar fixed inset-y-0 left-0 z-40 flex w-72 -translate-x-full flex-col border-r px-4 py-6 transition-[transform] duration-300 ease-[cubic-bezier(0.16,1,0.3,1)] lg:sticky lg:top-0 lg:h-screen lg:w-auto lg:translate-x-0"
                :class="{ 'translate-x-0': menuOpen, 'bh-sidebar--collapsed': sidebarCollapsed }"
            >
                <div class="bh-sidebar__header flex items-center justify-between gap-4 px-3">
                    <a href="{{ $homeUrl }}" class="bh-brand" aria-label="Barvel, inicio">
                        <img src="{{ asset('images/logo.png') }}" alt="Barvel" class="bh-brand__wordmark h-10 w-auto shrink-0 object-contain">
                        <img src="{{ asset('images/isotipo.png') }}" alt="Barvel" width="40" height="40" class="bh-brand__isotype h-10 w-10 shrink-0 object-contain">
                    </a>
                    <button type="button" class="bh-sidebar__collapse-button hidden rounded-md p-2 text-barvelio-subtle transition-colors duration-150 hover:bg-barvelio-surface-muted hover:text-barvelio-ivory focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold active:scale-95 motion-reduce:transition-none lg:inline-flex" x-on:click="sidebarCollapsed = ! sidebarCollapsed; localStorage.setItem('bh-sidebar-collapsed', sidebarCollapsed)" :aria-label="sidebarCollapsed ? 'Expandir menú lateral' : 'Contraer menú lateral'" :title="sidebarCollapsed ? 'Expandir menú lateral' : 'Contraer menú lateral'">
                        <x-ui.icon name="arrow-right" class="h-4 w-4 transition-transform duration-150 motion-reduce:transition-none" x-bind:class="sidebarCollapsed ? 'rotate-0' : 'rotate-180'" />
                    </button>
                    <button type="button" class="rounded-md p-2 text-barvelio-subtle transition-colors duration-150 hover:bg-barvelio-surface-muted hover:text-barvelio-ivory focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold active:scale-95 motion-reduce:transition-none lg:hidden" x-on:click="menuOpen = false" aria-label="Cerrar menú">
                        <x-ui.icon name="close" class="h-5 w-5" />
                    </button>
                </div>

                <nav class="mt-10 space-y-1" aria-label="Navegación de barbería">
                    @if ($canManageMembers)
                        <p class="px-3 pb-2 text-[11px] font-semibold uppercase tracking-[0.14em] text-barvelio-subtle">Operación</p>
                    @else
                        <p class="px-3 pb-2 text-[11px] font-semibold uppercase tracking-[0.14em] text-barvelio-subtle">Mi trabajo</p>
                    @endif
                    <x-ui.nav-link :href="$homeUrl" :active="$activePage === 'dashboard'" class="transition-[background-color,color,transform] duration-150 ease-out active:scale-[0.99] motion-reduce:transition-none">
                        <x-ui.icon name="home" class="h-5 w-5" />
                        Inicio
                    </x-ui.nav-link>

                    @if ($canManageMembers)
                        <x-ui.nav-link :href="route('tenant.appointments.index', $barbershop)" :active="$activePage === 'appointments'" class="transition-[background-color,color,transform] duration-150 ease-out active:scale-[0.99] motion-reduce:transition-none">
                            <x-ui.icon name="calendar" class="h-5 w-5" />
                            Agenda
                        </x-ui.nav-link>
                        @if ($canViewCustomers)
                            <x-ui.nav-link :href="route('tenant.customers.index', $barbershop)" :active="$activePage === 'customers'" class="transition-[background-color,color,transform] duration-150 ease-out active:scale-[0.99] motion-reduce:transition-none">
                                <x-ui.icon name="clients" class="h-5 w-5" />
                                Clientes
                            </x-ui.nav-link>
                        @endif
                        <x-ui.nav-link :href="route('tenant.members.index', $barbershop)" :active="$activePage === 'members'" class="transition-[background-color,color,transform] duration-150 ease-out active:scale-[0.99] motion-reduce:transition-none">
                            <x-ui.icon name="team" class="h-5 w-5" />
                            Equipo
                        </x-ui.nav-link>
                        <x-ui.nav-link :href="route('tenant.barber-availability.index', $barbershop)" :active="$activePage === 'barber-availability'" class="transition-[background-color,color,transform] duration-150 ease-out active:scale-[0.99] motion-reduce:transition-none">
                            <x-ui.icon name="availability" class="h-5 w-5" />
                            Disponibilidad
                        </x-ui.nav-link>

                        <p class="px-3 pb-2 pt-4 text-[11px] font-semibold uppercase tracking-[0.14em] text-barvelio-subtle">Negocio</p>
                        <x-ui.nav-link :href="route('tenant.services.index', $barbershop)" :active="$activePage === 'services'" class="transition-[background-color,color,transform] duration-150 ease-out active:scale-[0.99] motion-reduce:transition-none">
                            <x-ui.icon name="services" class="h-5 w-5" />
                            Servicios
                        </x-ui.nav-link>
                        <x-ui.nav-link :href="route('tenant.business-hours.index', $barbershop)" :active="$activePage === 'business-hours'" class="transition-[background-color,color,transform] duration-150 ease-out active:scale-[0.99] motion-reduce:transition-none">
                            <x-ui.icon name="hours" class="h-5 w-5" />
                            Horarios
                        </x-ui.nav-link>
                        @if ($canManageBranding)
                            <x-ui.nav-link :href="route('tenant.branding.edit', $barbershop)" :active="$activePage === 'branding'" class="transition-[background-color,color,transform] duration-150 ease-out active:scale-[0.99] motion-reduce:transition-none">
                                <img src="{{ asset('images/icons/brand-palette.png') }}" alt="" class="h-5 w-5" width="20" height="20" aria-hidden="true">
                                Marca
                            </x-ui.nav-link>
                        @endif
                        <details data-report-navigation="desktop mobile" class="group mt-6 border-t border-barvelio-border pt-5" @if ($activePage === 'reports') open @endif>
                            <summary title="Reportes" class="flex cursor-pointer list-none items-center justify-between gap-3 rounded-lg px-3 py-2.5 text-sm font-semibold text-barvelio-muted transition-colors duration-150 hover:bg-barvelio-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold active:scale-[0.99] motion-reduce:transition-none [&::-webkit-details-marker]:hidden">
                                <span class="inline-flex items-center gap-3">
                                    <x-ui.icon name="status" class="h-5 w-5" />
                                    Reportes
                                </span>
                                <x-ui.icon name="arrow-right" class="h-4 w-4 shrink-0 rotate-90 transition-transform duration-150 group-open:-rotate-90 motion-reduce:transition-none" />
                            </summary>
                            <div class="mt-1 space-y-1 pl-2">
                                @foreach ([
                                    'summary' => 'Resumen de citas',
                                    'evolution' => 'Evolución de atenciones',
                                    'demand' => 'Demanda por día y horario',
                                    'services' => 'Servicios más realizados',
                                    'barbers' => 'Actividad por barbero',
                                    'customers' => 'Clientes nuevos y recurrentes',
                                ] as $report => $reportLabel)
                                    <x-ui.nav-link :href="route('tenant.reports.'.$report, $barbershop)" :active="request()->routeIs('tenant.reports.'.$report)" class="transition-[background-color,color,transform] duration-150 ease-out active:scale-[0.99] motion-reduce:transition-none">
                                        {{ $reportLabel }}
                                    </x-ui.nav-link>
                                @endforeach
                            </div>
                        </details>
                    @else
                        <x-ui.nav-link :href="route($personalNavigation ? 'tenant.personal.appointments.index' : 'tenant.appointments.index', $barbershop)" :active="$activePage === 'appointments'" class="transition-[background-color,color,transform] duration-150 ease-out active:scale-[0.99] motion-reduce:transition-none">
                            <x-ui.icon name="calendar" class="h-5 w-5" />
                            Mi agenda
                        </x-ui.nav-link>
                        @if ($personalNavigation)
                            <x-ui.nav-link :href="route('tenant.personal.availability.index', $barbershop)" :active="$activePage === 'barber-availability'" class="transition-[background-color,color,transform] duration-150 ease-out active:scale-[0.99] motion-reduce:transition-none">
                                <x-ui.icon name="hours" class="h-5 w-5" />
                                Mi disponibilidad
                            </x-ui.nav-link>
                        @elseif ($canViewCustomers)
                            <x-ui.nav-link :href="route('tenant.customers.index', $barbershop)" :active="$activePage === 'customers'" class="transition-[background-color,color,transform] duration-150 ease-out active:scale-[0.99] motion-reduce:transition-none">
                                <x-ui.icon name="clients" class="h-5 w-5" />
                                Mis clientes
                            </x-ui.nav-link>
                        @endif
                        <x-ui.nav-link :href="route('tenant.barber-services.self.edit', $barbershop)" :active="$activePage === 'barber-services'" class="transition-[background-color,color,transform] duration-150 ease-out active:scale-[0.99] motion-reduce:transition-none">
                            <x-ui.icon name="services" class="h-5 w-5" />
                            Mis servicios
                        </x-ui.nav-link>
                        <x-ui.nav-link :href="route('profile.edit')" class="transition-[background-color,color,transform] duration-150 ease-out active:scale-[0.99] motion-reduce:transition-none">
                            <x-ui.icon name="profile" class="h-5 w-5" />
                            Mi perfil
                        </x-ui.nav-link>
                    @endif
                </nav>

                @if ($showGoogleCalendarConnectionButton)
                    <nav class="mt-auto mb-4" aria-label="Integraciones de barbería">
                        <button type="button" x-on:click="$dispatch('open-modal', 'google-calendar-connection')" aria-haspopup="dialog" aria-controls="google-calendar-connection-dialog" class="flex min-h-14 w-full items-center justify-center gap-2 rounded-lg border border-barvelio-border bg-barvelio-surface px-3 py-2 text-center text-xs font-semibold leading-4 text-barvelio-ivory transition-colors duration-150 hover:border-barvelio-subtle hover:bg-barvelio-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold active:scale-[0.99] motion-reduce:transition-none" :class="sidebarCollapsed ? 'lg:justify-center lg:px-2' : ''" title="{{ $googleCalendarButtonLabel }}">
                            <img src="{{ asset('images/icons/google-calendar.png') }}" alt="" class="h-12 w-12 shrink-0" aria-hidden="true">
                            <span :class="sidebarCollapsed ? 'lg:sr-only' : ''">{{ $googleCalendarButtonLabel }}</span>
                        </button>
                    </nav>
                @endif

                <x-ui.surface as="div" class="{{ $showGoogleCalendarConnectionButton ? '' : 'mt-auto' }} p-4">
                    <p class="text-sm font-semibold text-barvelio-ivory">{{ $barbershop->name }}</p>
                </x-ui.surface>
            </aside>

            <div class="min-w-0">
                <header class="bh-topbar sticky top-0 z-30 flex min-h-16 items-center justify-between gap-3 border-b px-4 sm:px-6 lg:px-8">
                    <div class="flex items-center gap-3">
                        <button type="button" x-ref="mobileMenuTrigger" class="rounded-md p-2 text-barvelio-muted transition-colors duration-150 hover:bg-barvelio-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold active:scale-95 motion-reduce:transition-none lg:hidden" x-on:click="menuOpen = true" aria-label="Abrir menú">
                            <x-ui.icon name="menu" class="h-5 w-5" />
                        </button>
                        @if ($barbershop->brand_logo_path)
                            <img src="{{ route('tenant.branding.asset', [$barbershop, 'logo']) }}" alt="" class="h-9 w-9 shrink-0 rounded-md bg-barvelio-ivory object-contain p-0.5">
                        @endif
                        <div class="min-w-0">
                            <p class="truncate text-sm font-semibold text-barvelio-ivory">{{ $barbershop->name }}</p>
                        </div>
                    </div>
                    <div class="flex items-center gap-3">
                        <div class="hidden text-right sm:block">
                            <p class="text-sm font-semibold text-barvelio-ivory">{{ Auth::user()->name }}</p>
                            <p class="text-xs text-barvelio-muted">{{ $roleLabel }}</p>
                        </div>
                        <div class="bh-user-avatar" aria-hidden="true">{{ str(Auth::user()->name)->substr(0, 1)->upper() }}</div>
                        <x-account-settings-menu :tenant-settings-url="$canManageMembers && $activePage !== 'account-security' ? route('tenant.settings.edit', $barbershop) : null" />
                        <form method="POST" action="{{ route('logout') }}">
                            @csrf
                            <button type="submit" class="rounded-md p-2 text-barvelio-subtle transition-colors duration-150 hover:bg-barvelio-surface-muted hover:text-barvelio-ivory focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold active:scale-95 motion-reduce:transition-none" aria-label="Cerrar sesión">
                                <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M10 17l5-5-5-5m5 5H3m8-8v-1a2 2 0 0 1 2-2h6a2 2 0 0 1 2 2v18a2 2 0 0 1-2 2h-6a2 2 0 0 1-2-2v-1"/></svg>
                            </button>
                        </form>
                    </div>
                </header>
                <main class="p-4 sm:p-6 lg:p-8">
                    <x-credential-security-notice />
                    <x-pwa-controls :barbershop="$barbershop" />
                    {{ $slot }}
                </main>
                <x-credits-footer />
            </div>
        </div>
        @if ($showGoogleCalendarConnectionButton)
            @include('tenant.partials.google-calendar-modal')
        @endif
        @isset($feedback)
            {{ $feedback }}
        @else
            <x-form-feedback />
        @endisset
        <x-session-monitor />
    </body>
</html>
