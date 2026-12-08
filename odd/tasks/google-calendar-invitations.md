# Google Calendar invitations
Branch: `feat/google-calendar-invitations`.

## Specs

- S1: «Quiero ampliar la integración existente de Google Calendar para que los clientes reciban invitaciones de calendario asociadas a la cuenta del barbero, similar a Calendly.»
- S2: «Actualmente GoogleCalendarClient utiliza sendUpdates=none y aparentemente no incluye attendees.»
- S3: «Implementa una opción por barbero para habilitar el envío automático de invitaciones. Contempla creación, reagendamiento y cancelación de citas, clientes sin correo, idempotencia y reintentos de sincronización.»
- S4: «Verifica si calendar.app.created permite todo este flujo antes de ampliar los scopes. No solicites acceso a Gmail ni a calendarios personales si no es necesario.»
- S5: «Conserva la arquitectura existente, la separación multitenant y la sincronización mediante colas. Incluye pruebas automatizadas. Trabaja en una rama independiente y no hagas merge a main.»

## Tasks

- T1 · S3, S5 · per-barber preference, tenant-scoped self-service UI and tests · worker · done in `1297246`
- T2 · S1–S5 · queued invitation lifecycle and recoverable idempotency with tests · worker / parent · done in `8e2225e`
- T3 · S1–S5 · independent risk verification and integrated checks · verifier / parent · done in this tracking closure

## Log

L1 (original request):

> Quiero ampliar la integración existente de Google Calendar para que los clientes reciban invitaciones de calendario asociadas a la cuenta del barbero, similar a Calendly.
>
> Actualmente GoogleCalendarClient utiliza sendUpdates=none y aparentemente no incluye attendees.
>
> Implementa una opción por barbero para habilitar el envío automático de invitaciones. Contempla creación, reagendamiento y cancelación de citas, clientes sin correo, idempotencia y reintentos de sincronización.
>
> Verifica si calendar.app.created permite todo este flujo antes de ampliar los scopes. No solicites acceso a Gmail ni a calendarios personales si no es necesario.
>
> Conserva la arquitectura existente, la separación multitenant y la sincronización mediante colas. Incluye pruebas automatizadas. Trabaja en una rama independiente y no hagas merge a main.

L2: Official Google Calendar API references list `calendar.app.created` for `events.insert`, `events.get`, `events.patch`, and `events.delete`. Keep the existing scope and app-created secondary calendar. RDD is off in this clone.

L3: First T1 worker truncated the existing test before any implementation. The parent restored exactly that file from the index with explicit user authorization and confirmed no residual diff (659 lines). Resume using targeted exact replacements only.

L4: T1 RED: 4 missing-route errors (exit 2). GREEN and independent verification: 29 tests, 160 assertions, exit 0; Pint and diff whitespace check passed. S3/S5 pass for the preference slice.

L5: T2 writer observed RED for missing attendee and remote reconciliation; parent reproduced a further lost-PATCH-response failure (exit 2) and made the marker canonical across INSERT/PATCH. A repeated worker delivery, opt-out, missing/invalid email and cross-tenant data are covered by HTTP fakes. Both focused suites GREEN: 47 tests, 231 assertions, exit 0; Pint and git diff --check passed.

L6: Both independent verifiers passed their slices; the final verifier passed S1–S5 and reran the two focused suites (47 tests / 231 assertions). Full suite: `APP_URL=http://localhost php artisan test --compact`, exit 0, 958 passed / 3 skipped (PostgreSQL-only concurrency checks under the configured SQLite test environment), 8,425 assertions. No live Google email delivery test ran. `git diff --check main...HEAD` passed. The two implementation commits form separate review slices: `1297246` (preference, 140 changed lines) and `8e2225e` (queue flow, 310 changed lines). No push or merge. Risk: item 2 (tenant-scoped data sent externally; independent verification passed).
