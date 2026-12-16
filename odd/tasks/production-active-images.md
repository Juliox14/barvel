# Production active images
Branch: `fix/production-active-images`. Verification is local only.

## Specs
- S1: “Corrige este problema estableciendo una única fuente de verdad para las imágenes activas. Garantiza consistencia entre deploy, rollback, backups y recreación de contenedores.”
- S2: “Implementa un procedimiento seguro para recargar la configuración de producción respetando la versión activa y el bloqueo de operaciones concurrentes. Considera escrituras atómicas, recuperación ante fallos y compatibilidad con el controlador restringido existente.”
- S3: “Añade pruebas de regresión y actualiza la documentación operativa.”
- S4: “Trabaja en una rama independiente, sin ejecutar cambios en producción ni hacer merge a main.”
- S5: “Recarga de configuración después de un despliegue.”; “Recarga después de un rollback.”; “Fallo parcial durante la recreación de contenedores.”; “Operaciones concurrentes de backup, deploy y reload.”; “Actualización de la infraestructura existente en producción sin perder datos ni modificar secretos.”
- S6: “Comprueba también que los backups predeploy sigan funcionando y que no sea posible levantar accidentalmente imágenes obsoletas.”
- S7: “Cuando termines, prepara un procedimiento exacto y seguro para actualizar nuestra infraestructura actual del VPS, incluyendo cómo revertir los cambios si algo falla.”

## Tasks
- T1 — S1–S7 — done; implementation, regressions and runbook independently verified; `d1073f4`.

## Log

### L1
Detectamos un problema en producción: el controlador registra correctamente los digests de la versión desplegada, pero compose.env conserva los digests iniciales. Al recrear contenedores para actualizar variables de app.env, se levantaron imágenes antiguas de Laravel mientras Nginx permaneció actualizado.

Corrige este problema estableciendo una única fuente de verdad para las imágenes activas. Garantiza consistencia entre deploy, rollback, backups y recreación de contenedores.

Implementa un procedimiento seguro para recargar la configuración de producción respetando la versión activa y el bloqueo de operaciones concurrentes. Considera escrituras atómicas, recuperación ante fallos y compatibilidad con el controlador restringido existente.

Añade pruebas de regresión y actualiza la documentación operativa. Trabaja en una rama independiente, sin ejecutar cambios en producción ni hacer merge a main.

### L2
Aplica los cambios y ejecuta las pruebas de regresión y de infraestructura.

Verifica especialmente estos escenarios:
- Recarga de configuración después de un despliegue.
- Recarga después de un rollback.
- Fallo parcial durante la recreación de contenedores.
- Operaciones concurrentes de backup, deploy y reload.
- Actualización de la infraestructura existente en producción sin perder datos ni modificar secretos.

Comprueba también que los backups predeploy sigan funcionando y que no sea posible levantar accidentalmente imágenes obsoletas.

Cuando termines, prepara un procedimiento exacto y seguro para actualizar nuestra infraestructura actual del VPS, incluyendo cómo revertir los cambios si algo falla.

No hagas merge a main ni ejecutes cambios en producción todavía.

### L3 — Local evidence
- Regression RED: missing reload operation, scheduled backup ignored a pending transition, and Compose accepted the legacy image names. An initial runner invocation found no `python` alias; the installed `python3` ran the checks.
- GREEN: 39 infrastructure tests passed, including a real shared `flock` with simulated deploy, backup and reload commands. All five VPS runbook shell blocks parsed with `bash -n`; `git diff --check` passed.
- Docker smoke passed on the local Unix socket with existing local images, an isolated Compose project and disposable volumes. No VPS or production state was contacted.
- Independent verification passed S1–S7 after reconciling the reversal finding: an isolated check with the previous controller, backup and real Compose resolution confirmed that legacy backup, predeploy and rollback inject the correct pair with clean `compose.env`; standalone Compose fails closed.
- Slice boundary: `d1073f4` holds the coupled controller/backup/Compose signature transition, its tests and operator runbook as one atomic upgrade unit (608 changed lines). Delivery shape is deferred; no push or merge.
