# Move Los Muchachos safely, then convert the demo into a real tenant

This is a design for future manual administrative tooling, not an executable import/reset/delete implementation. No deployment workflow may seed, import, reset or delete a tenant. Those operations require separate, scoped operator authorization.

## Current inventory

Read-only local PostgreSQL queries during this implementation confirmed:

| Item | Observed value |
| --- | --- |
| Tenant ID / slug | `11` / `los-muchachos` |
| Status / timezone | active / America/Mexico_City |
| Memberships / barbers / services | 3 / 2 / 4 |
| Customers / appointments | 14 / 15 |
| Customers whose email ends in `@example.test` | 6 |
| Google Calendar connections | 1 |
| Staff membership users also linked to another tenant | 0 |

These counts are a dated planning snapshot, not an export manifest. They do not prove that customer identities are unshared, that any appointment is real, or that all other dependencies are absent. No passwords, tokens, email addresses or customer records were extracted.

`database/seeders/LosMuchachosSampleDataSeeder.php` creates six sample customers and demo appointments, including future bookings. Dates, names and status cannot reliably distinguish real bookings from fictitious ones. An `example.test` address is an indicator, not permission to delete. The owner must approve a row/category inventory before the first production import.

## Dependency manifest

Discover and validate the actual schema at execution time; fail closed on new, unclassified tenant relationships rather than silently omitting them.

| Scope | Tables/data | Policy |
| --- | --- | --- |
| Tenant root/config | `barbershops`, branding, booking policy, location/timezone | Preserve in initial import; optionally preserve on reset. |
| Service configuration | `service_categories`, `services`, `barber_service`, prices | Import categories before services and remap both pivot ends; preserve as an explicit reset option. |
| Staff and hours | `memberships`, `barbers`, `business_hours`, `barber_availabilities` | Separate identities from tenant roles; retain staffing/hours only according to the chosen reset plan. |
| Operational/customer data | `customers`, `customer_preferences`, `appointments`, `appointment_events`, `customer_invitations` | Review real/demo classification; preserve approved history for import, remove operational records for demo reset. Never import live invitation tokens. |
| Integration state | `barber_google_calendar_connections`, `appointment_google_calendar_events` | Do not copy OAuth credentials or reuse demo external event IDs. Reconnect deliberately in production. |
| Tenant security settings | `module_containments` | Review individually; do not carry temporary demo blocks into production silently. |
| Shared/global identity | `users`, sessions, reset tokens, push subscriptions | Not owned by a tenant. Never bulk-copy or delete via a tenant predicate alone. |
| Audit/alerts | `security_audit_logs`, `security_alerts` | Tenant references lack foreign keys. Apply an explicit retention/anonymization policy and record the administrative operation outside the deleted tenant. |
| Global runtime state | cache/locks, jobs, failed jobs, batches | Not a tenant export. Never clear global tables to reset one tenant. |
| Files | local-disk `tenant-branding/<tenant-id>/` | Copy only validated referenced files; actual local disk root is `storage/app/private`. Rewrite numeric directory references on import. |

Important foreign-key direction: deleting a **user** can cascade to barber records. Deleting a barber or tenant does **not** cascade upwards and delete the user. Shared users remain protected regardless of whether the current membership count happens to be zero.

Appointments restrict service deletion; remove dependent appointments/events before dropping services. Category/service, barber/service and customer/preference relationships require ordered handling. Preserve foreign-key checks throughout; never disable them to force an import.

## Selective export and first import

1. **Inventory and classification:** select the tenant by exact ID and slug; inventory all reachable rows, shared identities and referenced files. Explicitly classify real vs demo records. Decide whether the initial production tenant is a demo or already contains approved real customer data.
2. **Freeze consistently:** schedule a short application maintenance window, stop scheduler/workers and drain running work. A row lock on `barbershops` or setting it inactive alone does not stop all writers or queued side effects. Until tenant-aware fencing exists, use a controlled application-wide pause and document its effect on other Barvel tenants.
3. **Export a consistent snapshot:** use a read-only repeatable snapshot, an explicit table/column allowlist and a dependency closure. Export referenced data only; do not dump all users. Record schema/migration version, source tenant, counts, approved exclusions, file sizes/checksums and package format version.
4. **Exclude secrets:** no local `.env`, `APP_KEY`, password hashes, remember/reset/invitation tokens, sessions, 2FA secrets/recovery codes, push endpoints/keys, OAuth tokens, queue payloads or production platform-admin privileges. Re-enroll approved users and integrations. Credentials must not appear in manifests, logs or reports.
5. **Package files safely:** reject absolute paths, `..`, symlinks, paths outside the tenant directory and checksum mismatches. Include only expected files, not the entire storage volume. Encrypt the bundle and transfer it through an operator-controlled channel.
6. **Simulate against production:** verify migration/format compatibility, slug uniqueness, identity conflicts, dependency completeness, destination disk space and file ownership. Existing destination tenants are never overwritten or merged by default. A repeated import is rejected using an import receipt/package ID rather than applied twice.
7. **Confirm the exact plan:** bind confirmation to operation, source/destination tenant, package hash, destination identity, selected options and simulation hash. A generic yes or slug alone is insufficient. Invalidate the plan if the source package or destination dependencies changed.
8. **Back up destination, then import:** create a fresh verified destination backup. Insert into a new tenant in one database transaction using a complete old-to-new ID map. Stage files outside the served tree, verify them, then promote them. Database and filesystem are not one transaction: record staging and compensation/recovery steps for interrupted promotion.
9. **Validate before activation:** verify counts after approved exclusions, foreign-key closure, pivots, tenant IDs, branding paths/hashes, timezone, prices, hours and role access. Confirm unrelated-tenant sentinel rows and files are unchanged. Activate only after the owner smoke test succeeds.

Global email collisions require explicit identity proof and approved linking; matching an email must not silently grant roles to an existing production account. Never carry `is_platform_admin` or local verified-login state through import. References to excluded actors need a documented safe mapping or nullable treatment, not an automatic assignment to an administrator.

Production `APP_KEY` and VAPID credentials remain production-owned. Reconnect Google Calendar under the production callback, and review backfill before enabling it so imported/demo bookings do not generate unwanted external events or notifications.

## Demo reset: remove operations, optionally retain setup

The future administrative interface should offer a **simulation first** and explicit retention switches for configuration, branding, service catalogue/prices and hours. Staff identities/memberships need a separate reviewed policy; they are not implicitly disposable operational data.

A reset plan lists exact counts and identifiers to remove: bookings/events, customer invitations, demo customer records/preferences and other tenant-specific operational state. Customers with retained real history cannot be removed by a partial reset that leaves dangling links. Retaining services while dropping their appointments is supported; dropping services requires handling restricted references first.

The simulation must also inventory customer reminders, invitations, queued work and Google Calendar mappings. Do not search-and-delete arbitrary serialized queue payloads or purge global queues. Quiesce work, use typed job-aware inspection, and abort on unclassified jobs. Do not send cancellation mail/push or delete remote calendar events as an accidental observer side effect.

Shared user accounts, global sessions and push subscriptions are not blanket reset targets. If a security action would revoke access in another tenant, disclose that impact and require distinct authorization. Revoke tenant-specific capabilities where possible.

## Complete tenant deletion

Complete deletion removes the tenant root, all tenant-owned rows, its branding files and tenant integration connections. It does not automatically delete shared global user identities, unrelated audit history, other tenants' queue jobs, calendars or external Google events.

Before deletion:

- Enumerate direct/indirect dependencies and classify unknown relationships.
- Decide audit retention/anonymization under the applicable policy; record a durable platform-level operation receipt.
- Review memberships **and** customer/barber links across every tenant, not memberships alone.
- Decide separately whether external resources require cleanup. That is an irreversible external operation, outside the local transaction, and needs its own explicit authorization and recovery limitations.

Execute ordered database changes under transaction and operation fencing. Quarantine tenant files first; remove the final directory only after validation and backup verification. A cleanup failure must remain visible and resumable, not be reported as successful deletion.

## Mandatory gates for reset and delete

| Gate | Required evidence |
| --- | --- |
| Simulation | Exact tenant ID/slug, operation, options, dependency/row/file counts, external effects, shared identities and plan digest. No writes during simulation. |
| Authorization | Administrative identity plus explicit confirmation bound to that exact, fresh simulation; refuse ambiguous names and wildcard selectors. |
| Backup | Successful encrypted snapshot of affected data/files and necessary restoration metadata. A manifest alone is not proof of restoration. |
| Restore proof | Restore into an isolated database and storage namespace; check counts, relationships, file hashes and access boundaries. |
| Concurrency | Exclusive operation lock plus application/job fencing; reject stale simulations and concurrent deploy/import/reset/delete. |
| Isolation | Tenant-scoped predicates at every step; before/after sentinels for another tenant and shared users. |
| Recovery | Durable phase/receipt records, transaction rollback for database errors, staged file recovery, no hidden external side effects. |

Backups created before a reset/deletion contain the removed personal data: keep them encrypted, access-controlled and subject to an explicit retention policy. Never promise that deleting live rows erases backup copies immediately.

## Future acceptance tests (before implementing this tooling)

- Two tenants sharing a user; import conflicts cannot grant roles or overwrite an account.
- Export/import with changed numeric IDs, categories, pivots and private branding paths.
- Fixture and real bookings mixed in one tenant; no heuristic deletion.
- Reset with each supported retention combination and restricted foreign keys.
- Delete tenant A while tenant B's rows, files, sessions and memberships remain intact.
- Malicious package paths, unexpected schema dependencies, missing/corrupt files and stale plan confirmation.
- Replayed import, concurrent jobs, failed backup, failed transaction and interrupted file promotion.
- Successful isolated restoration, including shared identity conflict handling.

## Operator boundary

No tenant lifecycle command is included in the production deploy entrypoint, SSH deployment protocol or GitHub Actions. Do not run `db:seed`, `migrate:fresh`, `migrate:refresh`, a whole-database restore or manual SQL deletes as a substitute. Implementation of the planned administrative tooling and any transfer/reset/delete require a separate approved task.
