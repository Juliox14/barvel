<x-tenant-layout :barbershop="$barbershop" :role-label="$roleLabel" active-page="members" :can-manage-members="$canManageMembers">
    <div class="mx-auto max-w-7xl space-y-6">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
            <div>
                <h1 class="text-2xl font-bold tracking-[-0.03em] text-barvelio-ivory sm:text-3xl">Equipo y accesos</h1>
                <p class="mt-1 max-w-2xl text-sm leading-6 text-barvelio-subtle">Administra quién puede acceder a {{ $barbershop->name }} y sus permisos.</p>
            </div>
            <button
                type="button"
                class="inline-flex min-h-11 w-fit shrink-0 items-center justify-center gap-2 rounded-lg bg-barvelio-gold px-4 py-2.5 text-sm font-semibold text-barvelio-dark transition hover:bg-barvelio-gold-soft focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold focus-visible:ring-offset-2 focus-visible:ring-offset-barvelio-dark"
                data-slide-over-trigger
                x-on:click="$dispatch('form-slide-over-open', { id: 'invite-member' })"
            >
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" d="M12 5v14m7-7H5"/></svg>
                Invitar miembro
            </button>
        </div>

        <section class="overflow-hidden rounded-xl border border-barvelio-border bg-barvelio-surface" aria-labelledby="team-members-heading">
            <header class="flex flex-col gap-2 border-b border-barvelio-border px-5 py-5 sm:flex-row sm:items-center sm:justify-between sm:px-6">
                <div>
                    <h2 id="team-members-heading" class="font-semibold text-barvelio-ivory">Miembros del equipo</h2>
                    <p class="mt-1 text-sm text-barvelio-subtle">Gestiona los roles y el acceso de cada persona.</p>
                </div>
                <span class="inline-flex w-fit items-center gap-2 rounded-lg border border-barvelio-border bg-barvelio-surface/70 px-3 py-2 text-sm text-barvelio-muted">
                    <svg class="h-4 w-4 text-barvelio-gold-soft" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8ZM22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                    {{ $memberships->count() }} {{ $memberships->count() === 1 ? 'miembro' : 'miembros' }}
                </span>
            </header>

            @if ($memberships->isNotEmpty())
                <div class="hidden grid-cols-[minmax(0,1.5fr)_minmax(9rem,0.65fr)_minmax(9rem,0.75fr)_auto] gap-4 border-b border-barvelio-border px-6 py-3 text-xs font-semibold uppercase tracking-wide text-barvelio-subtle lg:grid">
                    <x-sortable-grid-heading column="name" label="Miembro" :sort="$sortState['sort']" :direction="$sortState['direction']" />
                    <x-sortable-grid-heading column="role" label="Rol principal" :sort="$sortState['sort']" :direction="$sortState['direction']" />
                    <x-sortable-grid-heading column="status" label="Acceso" :sort="$sortState['sort']" :direction="$sortState['direction']" />
                    <span class="text-right">Acciones</span>
                </div>
                <div class="divide-y divide-barvelio-border">
                    @foreach ($memberships as $membership)
                                                @php
                            $isCurrentUser = Auth::id() === $membership->user_id;
                            $isOwnerTarget = $membership->role === \App\Models\Membership::ROLE_OWNER;
                            $additionalRoles = $membership->additionalRoles->pluck('role')->all();
                            $mayEdit = $actorIsOwner || (! $isOwnerTarget && $membership->role !== \App\Models\Membership::ROLE_ADMIN
                                && ! in_array(\App\Models\Membership::ROLE_ADMIN, $additionalRoles, true));
                            $editingThisMember = old('form_context') === 'member-'.$membership->id;
                            $selectedAdditionalRoles = $editingThisMember && old('additional_roles_submitted') === '1'
                                ? (array) old('additional_roles', [])
                                : $additionalRoles;
                            $professionalId = $professionalProfiles->get($membership->user_id);
                        @endphp
                        <article class="grid gap-4 px-5 py-5 sm:px-6 lg:grid-cols-[minmax(0,1.5fr)_minmax(9rem,0.65fr)_minmax(9rem,0.75fr)_auto] lg:items-center">
                            <div class="flex min-w-0 items-center gap-3">
                                <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-barvelio-surface-muted text-sm font-bold text-barvelio-gold-soft" aria-hidden="true">{{ str($membership->user->name)->substr(0, 1)->upper() }}</div>
                                <div class="min-w-0">
                                    <p class="truncate font-semibold text-barvelio-ivory">
                                        {{ $membership->user->name }}
                                        @if ($isCurrentUser)
                                            <span class="ml-1 rounded-full border border-barvelio-border bg-barvelio-surface-muted px-2 py-0.5 text-xs font-medium text-barvelio-muted">Tú</span>
                                        @endif
                                    </p>
                                    <p class="truncate text-sm text-barvelio-subtle">{{ $membership->user->email }}</p>
                                </div>
                            </div>

                            <div class="flex items-center justify-between gap-3 lg:block">
                                <span class="text-xs font-medium text-barvelio-subtle lg:hidden">Rol principal</span>
                                <span class="inline-flex rounded-lg border border-barvelio-border px-3 py-2 text-sm font-medium text-barvelio-muted">{{ $roleLabels[$membership->role] ?? $membership->role }}</span>
                                @if ($additionalRoles !== [])
                                    <span class="block text-xs text-barvelio-muted">Adicionales: {{ implode(', ', array_map(fn ($role) => $roleLabels[$role], $additionalRoles)) }}</span>
                                @endif
                            </div>

                            <div class="flex items-center justify-between gap-3 lg:block">
                                <span class="text-xs font-medium text-barvelio-subtle lg:hidden">Acceso</span>
                                <span @class([
                                    'inline-flex items-center gap-2 rounded-lg border px-3 py-2 text-sm font-medium',
                                    'border-emerald-400/25 bg-emerald-400/10 text-emerald-200' => $membership->status === \App\Models\Membership::STATUS_ACTIVE,
                                    'border-barvelio-gold/25 bg-barvelio-gold/10 text-barvelio-gold-soft' => $membership->status !== \App\Models\Membership::STATUS_ACTIVE,
                                ])>
                                    <span @class([
                                        'h-2 w-2 rounded-full',
                                        'bg-emerald-400' => $membership->status === \App\Models\Membership::STATUS_ACTIVE,
                                        'bg-barvelio-gold' => $membership->status !== \App\Models\Membership::STATUS_ACTIVE,
                                    ])></span>
                                    {{ $statusLabels[$membership->status] ?? $membership->status }}
                                </span>
                            </div>

                            <div class="flex flex-wrap justify-end gap-2">
                                @if ($professionalId !== null)
                                    <a href="{{ route('tenant.barbers.index', $barbershop) }}#professional-profile-{{ $professionalId }}" class="inline-flex min-h-10 items-center rounded-lg px-3 text-sm font-semibold text-barvelio-gold-soft underline-offset-4 hover:underline focus-visible:outline focus-visible:outline-2">Perfil profesional</a>
                                @endif
                                @if ($mayEdit)
                                <button
                                    type="button"
                                    class="inline-flex min-h-10 w-full items-center justify-center rounded-lg border border-barvelio-border px-4 py-2 text-sm font-semibold text-barvelio-muted transition hover:border-barvelio-border hover:bg-barvelio-surface-muted hover:text-barvelio-ivory focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold lg:w-auto"
                                    data-slide-over-trigger
                                    x-on:click="$dispatch('form-slide-over-open', { id: 'member-{{ $membership->id }}' })"
                                >
                                    Administrar
                                </button>
                                @endif
                            </div>
                        </article>

                        @if ($mayEdit)
                        <x-form-slide-over
                            id="member-{{ $membership->id }}"
                            title="Administrar miembro"
                            description="Gestiona el rol y el acceso de esta persona."
                            :open="$editingThisMember"
                        >
                            <div class="flex items-center gap-3 border-b border-barvelio-border pb-6">
                                <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-full bg-barvelio-surface-muted text-base font-bold text-barvelio-gold-soft" aria-hidden="true">{{ str($membership->user->name)->substr(0, 1)->upper() }}</div>
                                <div class="min-w-0">
                                    <p class="truncate font-semibold text-barvelio-ivory">{{ $membership->user->name }}</p>
                                    <p class="truncate text-sm text-barvelio-subtle">{{ $membership->user->email }}</p>
                                </div>
                            </div>

                            <form id="membership-update-{{ $membership->id }}" method="POST" action="{{ route('tenant.members.update', [$barbershop, $membership]) }}" class="space-y-5 pt-6" x-data="{ primaryRole: @js($editingThisMember ? old('role', $membership->role) : $membership->role) }">
                                @csrf
                                @method('PUT')
                                <input type="hidden" name="form_context" value="member-{{ $membership->id }}">
                                <input type="hidden" name="additional_roles_submitted" value="1">
                                @if ($editingThisMember)
                                    <x-appointment-blocking-error :barbershop="$barbershop" :blocking-message="$errors->first('appointments') ?: null" />
                                    @foreach ($errors->all() as $error)
                                        @unless (in_array($error, $errors->get('appointments'), true))
                                            <p role="alert" class="text-sm text-rose-300">{{ $error }}</p>
                                        @endunless
                                    @endforeach
                                @endif

                                @if ($isOwnerTarget || ! $actorIsOwner)
                                    <p class="text-sm text-barvelio-muted">Rol principal: <strong>{{ $roleLabels[$membership->role] }}</strong></p>
                                    <input type="hidden" name="role" value="{{ $membership->role }}">
                                @else
                                <div>
                                    <label for="role-{{ $membership->id }}" class="mb-2 block text-sm font-semibold text-barvelio-muted">Rol principal</label>
                                    <select id="role-{{ $membership->id }}" name="role" x-model="primaryRole" required class="block min-h-11 w-full rounded-lg border border-barvelio-border bg-barvelio-surface-muted px-3 py-2.5 text-sm text-barvelio-ivory transition focus:border-barvelio-gold focus:outline-none focus:ring-2 focus:ring-barvelio-gold/25" @if ($errors->has('role')) aria-invalid="true" @endif>
                                        @foreach (Arr::except($roleLabels, [\App\Models\Membership::ROLE_OWNER]) as $role => $label)
                                            <option value="{{ $role }}" @selected(($editingThisMember ? old('role', $membership->role) : $membership->role) === $role)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </div>

                                @endif

                                @if ($actorIsOwner)
                                    @php($offeredRoles = $isOwnerTarget ? ['barber'] : ['admin', 'barber'])
                                    <fieldset class="space-y-2">
                                        <legend class="text-sm font-semibold text-barvelio-muted">Roles adicionales</legend>
                                        <p class="text-sm text-barvelio-muted">El rol principal no se repite aquí.</p>
                                        @foreach ($offeredRoles as $extra)
                                            <label class="flex min-h-10 items-center gap-3 text-sm text-barvelio-ivory" x-show="primaryRole !== @js($extra)" @if ($membership->role === $extra) x-cloak @endif>
                                                <input type="checkbox" name="additional_roles[]" value="{{ $extra }}" @checked(in_array($extra, $selectedAdditionalRoles, true)) x-bind:disabled="primaryRole === @js($extra)" class="rounded border-barvelio-border bg-barvelio-surface-muted text-barvelio-gold focus:ring-barvelio-gold">
                                                {{ $roleLabels[$extra] }}
                                            </label>
                                        @endforeach
                                    </fieldset>
                                @endif

                                @if ($isOwnerTarget)
                                    <p class="text-sm text-barvelio-muted">Estado de la membresía: <strong>{{ $statusLabels[$membership->status] }}</strong></p>
                                    <input type="hidden" name="status" value="active">
                                @else
                                <div>
                                    <label for="status-{{ $membership->id }}" class="mb-2 block text-sm font-semibold text-barvelio-muted">Acceso</label>
                                    <select id="status-{{ $membership->id }}" name="status" required class="block min-h-11 w-full rounded-lg border border-barvelio-border bg-barvelio-surface-muted px-3 py-2.5 text-sm text-barvelio-ivory transition focus:border-barvelio-gold focus:outline-none focus:ring-2 focus:ring-barvelio-gold/25" @if ($errors->has('status')) aria-invalid="true" @endif>
                                        @foreach ($statusLabels as $status => $label)
                                            <option value="{{ $status }}" @selected(($editingThisMember ? old('status', $membership->status) : $membership->status) === $status)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                @endif
                            </form>

                            @unless ($isOwnerTarget)
                            <section class="mt-8 border-t border-barvelio-border pt-6" aria-labelledby="membership-danger-{{ $membership->id }}">
                                <h3 id="membership-danger-{{ $membership->id }}" class="font-semibold text-rose-300">Zona de peligro</h3>
                                <p class="mt-2 text-sm leading-6 text-barvelio-subtle">Al eliminar esta membresía, la persona perderá el acceso a {{ $barbershop->name }}.</p>
                                <form method="POST" action="{{ route('tenant.members.destroy', [$barbershop, $membership]) }}" onsubmit="return confirm('¿Eliminar esta membresía?');" class="mt-4">
                                    @csrf
                                    @method('DELETE')
                                    <input type="hidden" name="form_context" value="member-{{ $membership->id }}">
                                    <button type="submit" class="inline-flex min-h-10 items-center justify-center rounded-lg border border-rose-400/35 px-3.5 py-2 text-sm font-semibold text-rose-200 transition hover:bg-rose-400/10 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rose-300">Eliminar membresía</button>
                                </form>
                            </section>
                            @endunless

                            <x-slot:footer>
                                <button type="button" class="inline-flex min-h-11 items-center justify-center rounded-lg border border-barvelio-border px-4 py-2.5 text-sm font-semibold text-barvelio-muted transition hover:bg-barvelio-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold" x-on:click="hidePanel()">Cancelar</button>
                                <button type="submit" form="membership-update-{{ $membership->id }}" class="inline-flex min-h-11 items-center justify-center rounded-lg bg-barvelio-gold px-5 py-2.5 text-sm font-semibold text-barvelio-dark transition hover:bg-barvelio-gold-soft focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold">Guardar cambios</button>
                            </x-slot:footer>
                        </x-form-slide-over>
                        @endif
                    @endforeach
                </div>
            @else
                <div class="px-5 py-14 text-center sm:px-6">
                    <div class="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-barvelio-surface-muted text-barvelio-subtle"><svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8ZM22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/></svg></div>
                    <h3 class="mt-4 font-semibold text-barvelio-ivory">Todavía no hay miembros registrados</h3>
                    <p class="mx-auto mt-1 max-w-md text-sm leading-6 text-barvelio-subtle">Invita a la primera persona para que forme parte del equipo de esta barbería.</p>
                    <button type="button" class="mt-5 inline-flex min-h-11 items-center justify-center rounded-lg bg-barvelio-gold px-4 py-2.5 text-sm font-semibold text-barvelio-dark transition hover:bg-barvelio-gold-soft focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold" data-slide-over-trigger x-on:click="$dispatch('form-slide-over-open', { id: 'invite-member' })">Invitar miembro</button>
                </div>
            @endif
        </section>

        <x-form-slide-over
            id="invite-member"
            title="Invitar miembro"
            description="Crea la cuenta y el perfil de agenda del nuevo barbero."
            :open="old('form_context') === 'invite-member'"
        >
            <p class="mb-6 text-sm leading-6 text-barvelio-subtle">La persona recibirá un enlace para verificar su correo y configurar su contraseña antes de iniciar sesión.</p>
            <form id="member-invitation" method="POST" action="{{ route('tenant.barbers.invitations.store', $barbershop) }}" class="space-y-5">
                @csrf
                <input type="hidden" name="form_context" value="invite-member">

                <div>
                    <label for="account_name" class="mb-2 block text-sm font-semibold text-barvelio-muted">Nombre completo</label>
                    <input id="account_name" name="account_name" type="text" value="{{ old('account_name') }}" required autocomplete="name" class="block min-h-11 w-full rounded-lg border border-barvelio-border bg-barvelio-surface-muted px-3 py-2.5 text-sm text-barvelio-ivory placeholder:text-barvelio-subtle focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold" @if ($errors->has('account_name')) aria-invalid="true" @endif>
                </div>

                <div>
                    <label for="account_email" class="mb-2 block text-sm font-semibold text-barvelio-muted">Correo electrónico</label>
                    <input id="account_email" name="account_email" type="email" value="{{ old('account_email') }}" required autocomplete="email" class="block min-h-11 w-full rounded-lg border border-barvelio-border bg-barvelio-surface-muted px-3 py-2.5 text-sm text-barvelio-ivory placeholder:text-barvelio-subtle focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold" @if ($errors->has('account_email')) aria-invalid="true" @endif>
                </div>

                <div>
                    <label for="agenda_name" class="mb-2 block text-sm font-semibold text-barvelio-muted">Nombre para la agenda</label>
                    <input id="agenda_name" name="agenda_name" type="text" value="{{ old('agenda_name') }}" required class="block min-h-11 w-full rounded-lg border border-barvelio-border bg-barvelio-surface-muted px-3 py-2.5 text-sm text-barvelio-ivory placeholder:text-barvelio-subtle focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold" @if ($errors->has('agenda_name')) aria-invalid="true" @endif placeholder="Ej. Ana Cortes">
                </div>
            </form>

            <x-slot:footer>
                <button type="button" class="inline-flex min-h-11 items-center justify-center rounded-lg border border-barvelio-border px-4 py-2.5 text-sm font-semibold text-barvelio-muted transition hover:bg-barvelio-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold" x-on:click="hidePanel()">Cancelar</button>
                <button type="submit" form="member-invitation" class="inline-flex min-h-11 items-center justify-center rounded-lg bg-barvelio-gold px-5 py-2.5 text-sm font-semibold text-barvelio-dark transition hover:bg-barvelio-gold-soft focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold">Crear cuenta e invitar</button>
            </x-slot:footer>
        </x-form-slide-over>
    </div>
</x-tenant-layout>
