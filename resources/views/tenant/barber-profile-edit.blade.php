<x-tenant-layout :barbershop="$barbershop" :role-label="$roleLabel" active-page="personal-profile">
    <div class="mx-auto max-w-3xl space-y-5">
        <header>
            <h1 class="text-2xl font-bold tracking-tight text-barvelio-ivory sm:text-3xl">Mi perfil profesional</h1>
            <p class="mt-1 text-sm text-barvelio-muted">Actualiza cómo aparece tu nombre en la agenda de {{ $barbershop->name }}.</p>
        </header>

        @if (session('status'))
            <x-ui.alert title="Perfil profesional guardado">{{ session('status') }}</x-ui.alert>
        @endif

        <x-ui.surface class="p-5 sm:p-6">
            <form method="POST" action="{{ route('tenant.personal.profile.update', $barbershop) }}" class="space-y-5">
                @csrf
                @method('PUT')
                <div>
                    <label for="display_name" class="mb-2 block text-sm font-semibold text-barvelio-ivory">Nombre profesional</label>
                    <input type="text" id="display_name" name="display_name" value="{{ old('display_name', $barber->display_name) }}" maxlength="255" required
                        class="block min-h-11 w-full rounded-lg border border-barvelio-border bg-barvelio-surface-muted px-3 py-2 text-sm text-barvelio-ivory focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold"
                        aria-describedby="display-name-help @error('display_name') display-name-error @enderror" @error('display_name') aria-invalid="true" @enderror>
                    <p id="display-name-help" class="mt-2 text-sm text-barvelio-muted">Tu nombre de cuenta y tus permisos no cambian.</p>
                    @error('display_name')
                        <p id="display-name-error" class="mt-2 text-sm text-rose-300" role="alert">{{ $message }}</p>
                    @enderror
                </div>
                <button type="submit" class="inline-flex min-h-11 items-center justify-center rounded-lg bg-barvelio-gold px-4 text-sm font-semibold text-barvelio-dark hover:bg-barvelio-gold-soft focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold focus-visible:ring-offset-2 focus-visible:ring-offset-barvelio-surface">Guardar cambios</button>
            </form>
        </x-ui.surface>
    </div>
</x-tenant-layout>
