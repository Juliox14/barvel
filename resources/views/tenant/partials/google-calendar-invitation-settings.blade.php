<section class="space-y-3 rounded-lg border border-barvelio-border bg-barvelio-surface-muted p-4" aria-labelledby="google-calendar-invitation-title">
    <div>
        <h2 id="google-calendar-invitation-title" class="text-sm font-semibold text-barvelio-ivory">Invitaciones de calendario para clientes</h2>
        <p class="mt-1 text-sm leading-6 text-barvelio-muted">Al desactivarlas, dejarán de enviarse invitaciones nuevas. Los clientes que ya recibieron una invitación seguirán recibiendo actualizaciones de horario y cancelaciones.</p>
    </div>
    <form method="POST" action="{{ route('tenant.google-calendar.invitations.update', $barbershop) }}" class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        @csrf
        @method('PUT')
        <input type="hidden" name="send_customer_invitations" value="0">
        <label for="send-customer-invitations" class="flex items-center gap-3 text-sm text-barvelio-muted">
            <input id="send-customer-invitations" name="send_customer_invitations" type="checkbox" value="1" @checked($connection->send_customer_invitations) class="size-5 rounded border-barvelio-border text-barvelio-gold focus:ring-barvelio-gold">
            Enviar invitaciones automáticas a clientes
        </label>
        <button type="submit" class="inline-flex min-h-11 items-center justify-center rounded-lg border border-barvelio-border px-4 py-2 text-sm font-semibold text-barvelio-muted hover:bg-barvelio-surface focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-barvelio-gold">Guardar preferencia</button>
    </form>
</section>
