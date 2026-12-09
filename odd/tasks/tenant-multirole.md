# Tenant multirole
Implement approved tenant-scoped primary/additional roles and unified barber/admin UX. Branch: `feature/tenant-multirole`; base: `96314026c039e946965c9de9bca0f65bebdc1acf`.
Delivery: local work-unit commits, `ask-on-risk` only at publishing; forecast ~2000 authored lines across cohesive slices. Runner: `APP_URL=http://localhost php artisan test --compact`; PHP formatter: `vendor/bin/pint --dirty --format agent`. RDD validated off.

## Specs
S1. "Un usuario debe poder tener un rol principal y roles adicionales opcionales. Por ejemplo, un propietario también puede ser barbero, o un barbero puede ser administrador. El propietario ya posee los permisos administrativos, por lo que no necesita ese rol adicional."
S2. "Cuando un usuario tenga el rol de barbero, independientemente de su rol principal, debe poder ofrecer servicios, gestionar su disponibilidad y recibir citas como cualquier otro barbero."
S3. "Modelo de datos, roles, permisos y aislamiento entre tenants." "Asignación y revocación de roles adicionales." "Compatibilidad con los usuarios y funcionalidades existentes."
S4. "En cuanto a la UI/UX, quiero mantener una experiencia unificada, sin obligar al usuario a cambiar de rol o alternar entre dashboards para acceder a sus funcionalidades. La sidebar debe adaptarse dinámicamente a los roles y permisos del usuario, agrupando las opciones en secciones claramente diferenciadas."
S5. "Estas opciones son ilustrativas; analiza las funcionalidades y la navegación existentes para determinar la agrupación más adecuada. Evita opciones duplicadas, ambigüedades y conflictos de navegación. Considera también cómo adaptar el dashboard principal para usuarios multirrol, manteniendo una buena jerarquía visual y respetando el sistema de diseño actual de Barvel."
S6. "Explora el código, identifica los conflictos reales y propón una arquitectura escalable que evite duplicaciones innecesarias y escaladas de privilegios."
S7. "Que solo el propietario pueda otorgar administración." Clarification selected: "Solo retirar el rol de barbero" — "Puede recibir administración o cambiar el principal si conserva barber como rol principal o adicional; no puede dejar de ser barbero."
S8. "Yo digo que no deje cambiar el rol de un barbero si tiene citas futuras asignadas."
S9. "Apruebo todas tus recomendaciones" approves these recommendations (quoted): "Incluir las citas pendientes de atención; excluir canceladas, completadas y ausencias." "Incluir una cita que ya empezó pero todavía está en curso." "Evaluar fechas usando la zona horaria de la barbería." "Mostrar el motivo del bloqueo y un enlace a las citas que deben resolverse." "Recomiendo aplicar la misma protección a esas acciones" (deactivate professional profile, deactivate membership, remove member). "No habría cancelaciones automáticas."
S10. "Apruebo todas tus recomendaciones" approves: "¿Solo el propietario también puede revocar administración? Recomiendo que sí." "¿El administrador puede otorgar y retirar el rol de barbero? Recomiendo que sí, para gestionar el equipo, pero sin modificar roles ni acceso del propietario." "¿Quién cambia el rol principal? Recomiendo autorizarlo según los privilegios que se conceden o retiran, no tratarlo como un simple cambio de etiqueta." "La propiedad del negocio queda fuera del formulario ordinario de roles."
S11. "Apruebo todas tus recomendaciones" approves: "Mis servicios | Consultar los asignados; conservar la regla actual de precios particulares. No modificar el catálogo." "Mi disponibilidad | Editar únicamente la propia, respetando horarios y restricciones del negocio." "Mi perfil profesional | Editar los campos profesionales permitidos; no roles, pertenencia al tenant ni estado de acceso." "Mis citas | Mantener las operaciones actuales, siempre limitadas a sus citas." "si esa asignación seguirá siendo administrativa, como hoy."
S12. "Apruebo todas tus recomendaciones" approves: "un único Inicio, resumen administrativo compacto y agenda personal claramente diferenciada, reutilizando el sistema visual actual." "Cómo reconocer como barberos adicionales a propietarios y administradores que ya tienen perfil profesional." "Cómo tratar perfiles inactivos o datos inconsistentes sin reactivarlos automáticamente." "Confirmar las restricciones reales de unicidad de Barber." "Completar la matriz de pruebas de permisos, aislamiento, revocación y compatibilidad." "Asegurar que reservar una cita y retirar un rol simultáneamente no eludan el bloqueo."
S13. Authorization: "Puedes proceder con la implementación". No push, PR, merge or production database migration authorized.

## Tasks
T1 | S1,S3,S6,S12 | route: gentle-ai-worker (context backstop); status: done | primary/additional-role model, additive schema/backfill, tenant-aware role/capability queries and regression tests | Risk: items 1,2,3 | commit: 7375027
T2 | S1,S2,S3,S6-S10,S12 | route: gentle-ai-worker (context backstop); status: in_progress | T2a membership lifecycle/owner permissions/profile synchronization/appointment protection, then T2b bookability and effective-role consumers, tests; separate cohesive commits | Risk: items 1,2,3,4 | commit: pending
T3 | S2,S3,S6,S11 | route: gentle-ai-worker (context backstop); status: pending | separate personal appointments/availability/professional profile with shared domain logic, tests | Risk: items 2,3 | commit: pending
T4 | S4,S5,S7,S10-S12 | route: gentle-ai-worker (context backstop); status: pending | role editing UI, grouped sidebar and composed dashboard, regression tests | Risk: items 2,3 | commit: pending
T5 | S1-S13 | route: parent + gentle-ai-verify (Risk items 1,2,3,4) | status: pending | integration fixes, existing docs updated where needed, full checks and independent verification | commit: pending

## Log
L1. Original request (verbatim):
Quiero que planifiquemos el soporte multirrol para los usuarios de un tenant en Barvel. Analiza la implementación actual.

Un usuario debe poder tener un rol principal y roles adicionales opcionales. Por ejemplo, un propietario también puede ser barbero, o un barbero puede ser administrador. El propietario ya posee los permisos administrativos, por lo que no necesita ese rol adicional.

Cuando un usuario tenga el rol de barbero, independientemente de su rol principal, debe poder ofrecer servicios, gestionar su disponibilidad y recibir citas como cualquier otro barbero.

Analiza especialmente:

- Modelo de datos, roles, permisos y aislamiento entre tenants.
- Asignación y revocación de roles adicionales.
- Dashboard y navegación, separando las funcionalidades administrativas de las personales del barbero.
- Conflictos de rutas, controladores, middleware y vistas que actualmente dependen de un único rol. Por ejemplo, «Servicios» y «Mis servicios» podrían compartir una ruta, aunque tengan propósitos distintos.
- Compatibilidad con los usuarios y funcionalidades existentes.

En cuanto a la UI/UX, quiero mantener una experiencia unificada, sin obligar al usuario a cambiar de rol o alternar entre dashboards para acceder a sus funcionalidades. La sidebar debe adaptarse dinámicamente a los roles y permisos del usuario, agrupando las opciones en secciones claramente diferenciadas. Por ejemplo:

**Administración**
- Resumen general.
- Agenda general.
- Equipo.
- Servicios.
- Reportes.
- Configuración.

**Mi espacio de barbero**
- Mis citas.
- Mis servicios.
- Mi disponibilidad.
- Mi perfil profesional.

Estas opciones son ilustrativas; analiza las funcionalidades y la navegación existentes para determinar la agrupación más adecuada. Evita opciones duplicadas, ambigüedades y conflictos de navegación. Considera también cómo adaptar el dashboard principal para usuarios multirrol, manteniendo una buena jerarquía visual y respetando el sistema de diseño actual de Barvel.

Explora el código, identifica los conflictos reales y propón una arquitectura escalable que evite duplicaciones innecesarias y escaladas de privilegios.

Por ahora, no implementes nada. Revisemos primero la propuesta.

L2. Subsequent user decisions (verbatim):
"Que solo el propietario pueda otorgar administración.
Yo digo que no deje cambiar el rol de un barbero si tiene citas futuras asignadas."
Choice: "Solo retirar el rol de barbero".
"Qué más falta planificar?"
"Apruebo todas tus recomendaciones"
"Puedes proceder con la implementación"

L3. Implementation baseline: main at 96314026c039e946965c9de9bca0f65bebdc1acf; only unrelated untracked design/barvel-transactional-emails/handoffs.json and layout.json, preserve. .ai/rules absent. Current documented CI runner uses SQLite :memory:; never run migrate on development/production DB. RDD mode status: off (clone_local). Boost schema tool unavailable (call failed), use committed migrations as source and tests for schema. Barber uniqueness verified in migration 2026_10_02_000005_create_barbers_table.php. Context backstop requires bounded writers; phases are dependent, so sequential rather than artificial parallelism. Native review remains off; independent high-risk verification still required.
L4. Implementation choices accepted through proposal: retain unique(user_id,barbershop_id) and memberships.role primary; additional-only membership_roles table unique(membership_id,role); owner implies administration without redundant admin assignment; preserve Barber identifiers and inactive states; shared tenant-aware capabilities, separate administrative/self HTTP scopes. Existing scheduled timestamps are local wall-clock values interpreted with shop timezone; preserve convention rather than silently changing storage format.
L5. T1 complete, slice 7375027: worker RED missing APIs/backfill; GREEN 7 tests/23 assertions, regression 28/126; parent reran foundation 7/23 exit 0. Pint and diff-check pass. New APIs: Membership additionalRoles/effectiveRoles/hasRole/normalizeAdditionalRoles/canManageTenant/canWorkAsBarber and forTenantRole scope. T2 starts; adopt these APIs rather than a parallel resolver. T1 authored total 412 including tracking; publishing shape deferred until requested. Independent high-risk verification will cover the integrated feature at T5; no claim of final verification yet.
L6. First T2 worker returned partial: only admin-versus-owner HTTP regression and shop-row locks on store/update; tests 20/103 pass. Parent inspected actual diff (destroy still lacks shop lock); T2 remains in_progress. Cause: oversized unit returned unfinished with no failing check. Changed handoff to bounded T2a lifecycle/appointment guards; T2b consumer/bookability integration will follow, not duplicate same attempt. Child mxfr3crt-4-pis3 completed T2a: lifecycle/profile sync, 44/222 pass. No uncertain active previous child.
L7. Execution guard blocked parent continuation despite UI and chat authorization; user reauthorized verbatim: "Continuá la implementación en feature/tenant-multirole, con pruebas y commits locales, sin publicar ni fusionar." After harness update, read/test calls work again. Parent reconciled actual file and memory and reran T2a focused command: 44 tests/222 assertions exit 0, diff-check pass. T2 remains in_progress. Audit representation needs compatibility fix: preserve metadata.role scalar primary and add allow-listed before/after role/status fields instead of old>new encoding. Bounded child mxfruze6-5-m8h0 running that integration adjustment before T2a commit. No publication or merge authorized.
