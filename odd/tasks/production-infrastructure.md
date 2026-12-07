# Barvel production infrastructure
Objective: implement the approved repository-only Docker production infrastructure. Branch: `feat/production-infrastructure`.
Delivery: local work-unit commits only; strategy `ask-on-risk` when publication is requested. Checks: Python infrastructure tests, Docker Compose/build where available, Laravel/Node regression suites. Forecast: 1,800–2,600 authored lines across runtime, deployment control, backups, and CI/runbook slices.

## Specs

- S1: “Apruebo la arquitectura propuesta. Procede con la implementación de la infraestructura de producción en el repositorio.” “Implementa los Dockerfiles, Compose de producción, workflows, scripts de despliegue y rollback, plantillas de configuración y documentación operativa.”
- S2: “Caddy actualmente solo responde con un mensaje temporal. El upstream definitivo será `barvel-web:80`, mediante la red externa `proxy`.” “Conserva la configuración de desarrollo independiente de producción.”
- S3: “La rama de producción será `main`, con despliegue automático después de superar CI.” “Utilizaremos GHCR e imágenes inmutables identificadas por digest.”
- S4: “Aceptamos una ventana breve de mantenimiento.” “Conservaremos las últimas tres versiones válidas.”
- S5: “Planifica backups de PostgreSQL cada seis horas y respaldos externos cifrados. El proveedor de almacenamiento queda pendiente.”
- S6: “Mantén al usuario `deploy` restringido, sin acceso general a Docker ni sudo.”
- S7: “Verifica la configuración de proxies, HTTPS, cookies y aislamiento multitenant.”
- S8: “No te conectes al VPS, no realices despliegues reales, no publiques imágenes ni hagas push todavía. Valida localmente lo que sea posible y entrégame los pasos que deberemos ejecutar manualmente en el servidor.”

- S9: “Considera también que quiero iniciar producción con la barbería \"Los Muchachos\", conservando su configuración y los datos que tiene actualmente en mi base de datos local.”
- S10: “Planifica una exportación e importación selectiva del tenant, incluyendo sus relaciones y archivos persistentes, respetando la integridad referencial y el aislamiento multitenant.” “Identifica los datos de prueba, credenciales e integraciones que no deban trasladarse a producción.” “La importación deberá ser una operación manual, independiente del pipeline de despliegue, para evitar sobrescribir datos de producción en futuras actualizaciones.”
- S11: “Contempla también un mecanismo administrativo para reiniciar los datos operativos de un tenant específico, conservando opcionalmente su configuración, branding, servicios, precios y horarios.” “El objetivo es poder utilizar Los Muchachos como barbería de demostración y posteriormente incorporarla como cliente real sin conservar datos ficticios.”
- S12: “Incluye una opción de eliminación completa del tenant. Ambas operaciones deberán contar con simulación previa, confirmación explícita, respaldo, validación de dependencias y aislamiento multitenant.” “Estas operaciones deberán ser manuales e independientes del pipeline de despliegue.”

- S13: “Actualizar la prueba (recomendado)” — approved response to “¿Autorizás actualizar únicamente la prueba obsoleta de la landing para completar el CI, sin cambiar la interfaz ni omitir la prueba?”

## Tasks

- T1 | S1,S2,S7,S8 | route: bounded worker (context backstop) | done | Runtime, templates and isolation;11focused tests plus builds and isolated PostgreSQL/HTTP/maintenance/image smoke pass | commit: 64fa75c.
- T2 | S1,S3,S4,S6,S8 | route: bounded worker (context backstop) | done | Restricted socket controller/client, explicit rollback and3valid manifests;9tests pass, integration env corrected and independent blocker resolved | commit: 0fbcef0.
- T3 | S1,S5,S8 | route: bounded worker (context backstop) | done | Implement six-hour backup scheduling, encrypted offsite template and isolated restore guidance/tests; provider and real restore intentionally pending | commits: 5801197, 77c30a0, 2907cb1.
- T4 | S1,S3,S7,S8,S13 | route: bounded worker + parent | done | CI/proxy/runbook and authorized test-only correction; focused JS 3/3 and full JS 160/160 passed | commits: 620ee71 (landing test only), b588aed (production workflow, proxy configuration and runbook).
- T6 | S9–S12 | route: parent planning from read-only explorer | done | Document selective tenant import and safe reset/delete design only; no data operations/commands implemented | commit: 7f05ecc.
- T5 | S1–S13 | route: parent + independent verifier | done | Local Docker, PostgreSQL, Python, PHP and Node checks; independent manual-setup blocker corrected and rechecked. Remote operations remain explicitly deferred | evidence: L7–L8, L10.

## Log

L10 — Final local closure: the interrupted landing-test handoff left uninitialized GSAP targets; the focused run failed 2 of 3 with string zero versus numeric zero. Initialized the plain-object targets without touching production UI. Focused 3/3 and full JavaScript 160/160 passed, exit 0, without skips; `git diff --check` passed. Prior final PHP: 950 passed, 3 skipped, 8,394 assertions; isolated PostgreSQL concurrency: 2 passed, 76 assertions; infrastructure: 30 passed plus local Compose/Docker builds and runtime smoke. Review slice `620ee71` is the test-only correction; `b588aed` is the integrated CI/proxy/runbook slice (536 added lines, above the ~400-line target; decide delivery slicing separately before publishing). RDD was off; independent verification and its bounded recheck resolved the manual-setup blocker. No GitHub Actions run, image publication, push, VPS connection, deploy, live SSH/systemd activation, external backup/restore, or tenant data operation was performed. External encrypted backup provider selection and a real restore drill remain manual prerequisites.

L1 — User authorization (verbatim):

Apruebo la arquitectura propuesta. Procede con la implementación de la infraestructura de producción en el repositorio.

Consideraciones:

- Caddy actualmente solo responde con un mensaje temporal. El upstream definitivo será `barvel-web:80`, mediante la red externa `proxy`.
- La rama de producción será `main`, con despliegue automático después de superar CI.
- Utilizaremos GHCR e imágenes inmutables identificadas por digest.
- Aceptamos una ventana breve de mantenimiento.
- Conservaremos las últimas tres versiones válidas.
- Planifica backups de PostgreSQL cada seis horas y respaldos externos cifrados. El proveedor de almacenamiento queda pendiente.
- Mantén al usuario `deploy` restringido, sin acceso general a Docker ni sudo.
- Verifica la configuración de proxies, HTTPS, cookies y aislamiento multitenant.
- Conserva la configuración de desarrollo independiente de producción.

Implementa los Dockerfiles, Compose de producción, workflows, scripts de despliegue y rollback, plantillas de configuración y documentación operativa.

No te conectes al VPS, no realices despliegues reales, no publiques imágenes ni hagas push todavía. Valida localmente lo que sea posible y entrégame los pasos que deberemos ejecutar manualmente en el servidor.

L3 — Additional user request (verbatim):

Considera también que quiero iniciar producción con la barbería "Los Muchachos", conservando su configuración y los datos que tiene actualmente en mi base de datos local.

Planifica una exportación e importación selectiva del tenant, incluyendo sus relaciones y archivos persistentes, respetando la integridad referencial y el aislamiento multitenant.

Identifica los datos de prueba, credenciales e integraciones que no deban trasladarse a producción.

La importación deberá ser una operación manual, independiente del pipeline de despliegue, para evitar sobrescribir datos de producción en futuras actualizaciones.


Contempla también un mecanismo administrativo para reiniciar los datos operativos de un tenant específico, conservando opcionalmente su configuración, branding, servicios, precios y horarios.

El objetivo es poder utilizar Los Muchachos como barbería de demostración y posteriormente incorporarla como cliente real sin conservar datos ficticios.

Incluye una opción de eliminación completa del tenant. Ambas operaciones deberán contar con simulación previa, confirmación explícita, respaldo, validación de dependencias y aislamiento multitenant.

Estas operaciones deberán ser manuales e independientes del pipeline de despliegue.

Interpretation: tenant lifecycle additions are planning deliverables only; no import/export/reset/delete is executed or implemented without later scoped authorization. Data classification requires human review; no assumption that all local records are real.

L9 — Human approved interactive choice (verbatim): “Actualizar la prueba (recomendado)”. Question: “¿Autorizás actualizar únicamente la prueba obsoleta de la landing para completar el CI, sin cambiar la interfaz ni omitir la prueba?” Selected effect: adapt coverage to current behavior, no UI changes, no weakened/skipped test; rerun JavaScript and final checks. T4 unblocked for this test-only correction.

L8 — FullPHP finalGREEN:953total950pass3skip8394assertions. Node full158total157pass1fail: tests/landing-motion.test.js imports createDepthTimeline absent from current landing.js. Reproduced same failure exit1 on isolated base1e67243: pre-existing, not infra regression. CI intentionally retains check; human scope decision required before modifying unrelated legacy test. No test bypass or UI changes. Independent bounded manual-setup recheck resolved its only blocker. Source image hashes for bootstrap/app.php and config/deployment.php match current files. ActualGHAction/SSH/server/offsite operationalchecks remain unrun by authorization.

L7 — Final integration:30infrastructure tests pass; local isolatedPG concurrency2tests76assertionspass; old/new public-request differential on development /up with and without forwardedheaders identical exit/stdout/stderr. Upstream Action tagcheck found one setup-python SHA typo, corrected to actual v5.6.0 commit. Controller/backup reason env and workflow fullrefs reconciled; backup follows maintenance/quiescence. Independent verifier initial30infra+10PHPfocused checks passed; named missingGHCRconfig/staging install blocker, corrected explicit dirs/modes/login steps and boundedrecheck confirmed resolved. FullPHP final first run953total949pass1cookieDomainrepresentationfail3skip; test corrected to assert actual emitted host-only/HttpOnly cookie, focused3pass17assertions, final fullsuite running. RDDoff unchanged. Manual Cloudflare/Caddy validatedclientIP normalization prerequisite documented; no external config modified.

L6 — First image build failed because docker-php-ext-install attempted built-in PHP8.5 OPcache; verified base reports8.5.13 and built-in OPcache, removed redundant extension. Rebuild app/web exited0. Isolated local Compose smoke launched with unique project/network/volumes and synthetic credentials, never local application DB or production volume names.

L5 — Tenant planning committed as 7f05ecc; docs only. Full baseline recheck with process APP_URL=http://localhost passed947/950,3skipped,8377assertions exit0. Runtime worker returned partial: context exclusions and secret permissions unsafe. Parent observed RED2 then GREEN2 for context/DB-cache guards, corrected nginx front-controller precedence and image directory order; original9runtime tests pass. Local app/web build launched only after default-deny build context correction. No production data operations.

L4 — Baseline checks before source mutations: Docker29.8 / Compose5.5.1 / Buildx0.37.1 and Python3.14.4 available locally. First Laravel suite failed (950 tests, 808 failures, 9 errors, 3 skipped, 5 risky), predominantly unexpected404 responses; prior memory identifies local APP_URL mismatch. Re-run with process-only APP_URL=http://localhost launched; no local environment file changed. /tmp/gpJF4U4u/gentle-jobs-6p7cND/job-1.log retains exact output. Read-only Boost confirmed target tenant11, slug los-muchachos, active, timezone America/Mexico_City; no records exported or modified.

L2 — Approved architecture context: shared external Caddy is not managed by this project; dedicated PostgreSQL16; PHP8.5/FPM+nginx, database queue/cache/session, one worker and one scheduler; persistent private application files; runtime secrets not baked into images; digest-pinned releases, compatible-migration rollback and encrypted external backups. No automatic destructive database rollback or Docker-wide cleanup. Runtime, deployment control, backups and CI are separate local commit slices; publishing is forbidden. RDD explicitly off per native `gentle-ai review mode status`. Existing untracked `app/Http/Controllers/Http/` is outside scope and preserved.
