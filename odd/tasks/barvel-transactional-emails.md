# Barvel transactional emails
Branch: `feat/barvel-transactional-emails` · delivery strategy: ask-on-risk (no deployment or merge) · test runner: `php artisan test --compact`.

## Specs

- S1: «Mejora y unifica las plantillas de correos transaccionales de Barvel. Utiliza el branding oficial, traduce todos los textos al español y optimiza la visualización en dispositivos móviles y clientes de correo.»
- S2:
  - «Utiliza el logotipo oficial de Barvel o su isotipo, reutilizando los recursos existentes del proyecto.»
  - «Diseña una plantilla base elegante, minimalista y profesional, tomando como referencia los correos transaccionales de plataformas SaaS modernas.»
  - «Utiliza un fondo neutro, un contenedor central de aproximadamente 600 px, espacios generosos y una jerarquía tipográfica clara.»
  - «Incorpora el negro y dorado característicos de Barvel de manera sutil, cuidando el contraste y la legibilidad.»
  - «Utiliza encabezados descriptivos, textos concisos y botones de acción visualmente destacados.»
  - «Incluye un pie de página discreto con la identidad de Barvel y la información pertinente.»
  - «Evita elementos decorativos innecesarios, imágenes pesadas y diseños que parezcan correos publicitarios.»
- S3: «Para los correos de verificación de reservas, incluye el nombre de la barbería y presenta el código OTP en un bloque destacado, con tipografía grande y espaciado entre dígitos. Facilita su lectura y copiado e indica claramente su vigencia.»
- S4: «Adapta el contenido y la jerarquía visual según el propósito de cada correo: invitaciones, verificación, recuperación de contraseña, confirmación de citas, recordatorios, reagendamientos y cancelaciones.»
- S5: «Garantiza compatibilidad con Gmail, Outlook, Apple Mail y dispositivos móviles. Considera el modo oscuro, utiliza CSS compatible con clientes de correo y asegura una versión de texto plano.»
- S6: «Revisa posibles problemas de entregabilidad, sin modificar la lógica de autenticación ni la seguridad de los tokens.»
- S7: «Centraliza los componentes visuales para facilitar el mantenimiento y evitar duplicación de código. Genera vistas previas de las plantillas para que pueda aprobar el diseño antes de desplegarlo.»
- S8: «Trabaja en una rama independiente y no hagas merge a main.»

## Tasks

- T1 · S1-S7 · Shared presentation and active notification rendering, with HTML and plain-text regression tests · bounded writer + parent · done · `ed191ea`.
- T2 · S1-S8 · Render previews of live emails and the three appointment types with no email sender; compatibility and deliverability readback · parent · done for local render and structural readback, browser/client proof still unavailable · `a7e2b6c`.
- T3 · S3, S6 · Pass actual shop name and challenge TTL as guest booking email presentation data · parent · blocked on the `guest-context` review hunk · commit pending.

## Log

### L1

Mejora y unifica las plantillas de correos transaccionales de Barvel. Utiliza el branding oficial, traduce todos los textos al español y optimiza la visualización en dispositivos móviles y clientes de correo.

**Propuesta de diseño UI/UX:**
- Utiliza el logotipo oficial de Barvel o su isotipo, reutilizando los recursos existentes del proyecto.
- Diseña una plantilla base elegante, minimalista y profesional, tomando como referencia los correos transaccionales de plataformas SaaS modernas.
- Utiliza un fondo neutro, un contenedor central de aproximadamente 600 px, espacios generosos y una jerarquía tipográfica clara.
- Incorpora el negro y dorado característicos de Barvel de manera sutil, cuidando el contraste y la legibilidad.
- Utiliza encabezados descriptivos, textos concisos y botones de acción visualmente destacados.
- Incluye un pie de página discreto con la identidad de Barvel y la información pertinente.
- Evita elementos decorativos innecesarios, imágenes pesadas y diseños que parezcan correos publicitarios.

Para los correos de verificación de reservas, incluye el nombre de la barbería y presenta el código OTP en un bloque destacado, con tipografía grande y espaciado entre dígitos. Facilita su lectura y copiado e indica claramente su vigencia.

Adapta el contenido y la jerarquía visual según el propósito de cada correo: invitaciones, verificación, recuperación de contraseña, confirmación de citas, recordatorios, reagendamientos y cancelaciones.

Garantiza compatibilidad con Gmail, Outlook, Apple Mail y dispositivos móviles. Considera el modo oscuro, utiliza CSS compatible con clientes de correo y asegura una versión de texto plano.

Revisa posibles problemas de entregabilidad, sin modificar la lógica de autenticación ni la seguridad de los tokens.

Centraliza los componentes visuales para facilitar el mantenimiento y evitar duplicación de código. Genera vistas previas de las plantillas para que pueda aprobar el diseño antes de desplegarlo.

Trabaja en una rama independiente y no hagas merge a main.

### L2

Branch created from `6141df0`; RDD verified off for this clone. This is a local implementation and design approval, not authorization to deploy, publish, or merge.

### L3

Existing mail includes three invitation flows, two OTP flows, confirmation, framework email verification and password reset, and internal security alerts. Reminders, rescheduling, and cancellations use push; calendar invitations are rendered by Google. Provide email previews for those three appointment states without introducing new sends. The current app brand asset is `public/images/logo.png`. Localize the Laravel subjects without replacing signed URL generation. The narrow guest OTP issuer call-site diff is in review `barvel-email-scope`; other presentation work is running independently.

### L4

Writer proved the existing PHP test runner forwards `--no-interaction` and fails with exit 2 before running tests; use its documented direct PHPUnit command. Parent observed RED for the vendor light-only wrapper and English framework subjects, then GREEN for responsive HTML/actual framework copy and literal action URLs (18 tests, 178 assertions). Pint and `git diff --check` passed. The differential probe found identical original content, action URL, queue flag, channel, subject, exit code and stderr for the pre-existing security alert. The independent verifier passed the same focused command (18 tests, 178 assertions) and found no auth link or content defect in the shared renderer. The full PHP suite exited 0 (965 total, 962 passed, 3 skipped, 8,452 assertions). Continue rendered previews without applying the undecided service hunk.

### L5

Preview evidence: `design/barvel-transactional-emails/01-correos-transaccionales.html` contains 12 HTML/plain-text pairs rendered by Laravel from synthetic data, with selection for desktop/mobile/light/dark/text. Three appointment-event samples are marked as not sending. Canvas returned HTTP success for the right slug; the manifest, embedded data, logo, dark/mobile styles and JS syntax passed structural verification. Browser driving failed because the configured Gentle Shell executable could not be spawned (ENOENT), and `gentle-open` was not on PATH. No real-device, Gmail, Outlook, Apple Mail, or inbox-delivery test was performed. Before deployment validate HTTPS app and logo URLs, production transport and From address, SPF, DKIM, DMARC alignment, TLS and received headers. The default `log` transport sends nothing if left unconfigured and should not log real OTP/reset mail payloads.

Local feature boundaries: presentation `6141df0..ed191ea`; generated design preview `ed191ea..a7e2b6c`. The existing three commits ahead of `origin/main` preceded this feature. Do not publish, deploy, or merge to main; T3 remains gated on the exact review hunk.
