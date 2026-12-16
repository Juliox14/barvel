# Barvel production runtime

This unit builds two immutable release images from the same source: a PHP 8.5 FPM application image and a separate nginx web image. Production Compose runs a single app, queue worker, scheduler, PostgreSQL 16 instance and an on-demand Artisan service. Only nginx joins the external `proxy` network; Caddy continues to own public TLS and must route to `barvel-web:80`.

## Quick path

1. Build and publish the `app` and `web` Dockerfile targets through the separately authorized release process. Record each image by its registry digest; this runtime unit does not build, pull or publish images.
2. Install the production Compose file as the root-owned `/opt/apps/barvel/config/compose.production.yml`. Install a copy of `deploy/templates/compose.env.example` as `/opt/apps/barvel/config/compose.env`, set the real public hostname/database identity, with no image assignments. Inspect `docker network inspect proxy --format '{{range .Containers}}{{println .Name .IPv4Address}}{{end}}'`, identify Caddy's IPv4 address, remove its CIDR suffix, then set that literal IP as `CADDY_TRUSTED_IP` here and `TRUSTED_PROXIES` in `app.env`. If Caddy is recreated with a different address, update both files and use the locked reload procedure below; do not change Caddy configuration for this.
3. Provision `/opt/apps/barvel/secrets/app.env` from `deploy/templates/app.env.example` and `/opt/apps/barvel/secrets/postgres-password` as protected files. Keep the secret directory root-owned and mode `0700`. The bind-mounted app file must be root-owned, group `10001`, mode `0640` so the non-root PHP UID/GID 10001 can read it; it must not be writable by that group. The PostgreSQL password file remains root-owned mode `0600`. The PostgreSQL password file belongs to `barvel_bootstrap`, not the Laravel login. Use a separate non-superuser `barvel` role and password for `DB_USERNAME`/`DB_PASSWORD`; create it manually as described in [server setup](production.md) before running migrations. Never put either secret in Compose environment variables or image layers.
4. Connect the shared Caddy proxy container to the external Docker network named `proxy`, then configure its upstream as `barvel-web:80`. Do not publish a host port from this Compose project.
5. Bootstrap PostgreSQL and provision the database role through [server setup](production.md). Start Laravel and nginx through the [deployment controller](production-deployment.md), not direct Compose commands.

## Runtime contract

| Concern | Contract |
| --- | --- |
| Release images | The controller supplies immutable `repository@sha256:<64 hex>` references. `state/current.json` is the only source of the confirmed release; `compose.env` contains no image references. `app`, `worker`, `scheduler` and `artisan` all use the exact app reference. `web` uses the separate nginx target from that source release. |
| Services | Stable names are `web`, `app`, `worker`, `scheduler`, `postgres` and `artisan`; Compose project name is `barvel`. |
| Networks | `web` alone joins external `proxy` with alias `barvel-web` and private `private` (web-to-FPM). PHP services join the internal database network and a separate outbound `egress` network as needed. PostgreSQL is only on internal `database`; no app service joins `proxy`. |
| Ports and host policy | HTTP is port 80 inside the web container and is not published on the host. Nginx rejects unrecognized Host headers with status 444 and rejects the named virtual host unless the source is `127.0.0.1` (local health checks) or the exact `CADDY_TRUSTED_IP`. It resolves `app:9000` through Docker DNS at request time. No localhost/public HTTP fallback is configured. |
| HTTPS and cookies | Caddy terminates TLS. Set `APP_URL=https://<APP_HOST>` and `SESSION_SECURE_COOKIE=true`. Nginx overwrites forwarded host/port/proto with the validated public Host, port `443` and scheme `https`; other containers on the shared proxy network cannot submit trusted forwarded headers. Keep `TRUSTED_PROXIES` in `app.env` equal to the Caddy IP. The current app bootstrap still trusts all proxies; the separately scoped application hardening must consume `TRUSTED_PROXIES` before relying on Laravel's own proxy boundary. This unit does not configure Caddy. |
| Readiness | Nginx health-checks `GET /up` with the configured expected Host. The PHP `app` health check runs `php artisan migrate:status`, so it also requires a working database connection. Both checks must be healthy; migrations run separately with the `artisan` service. |
| Persistence | Explicit named volumes are `barvel_postgres_data`, `barvel_app_storage` and `barvel_maintenance_state`. The private app-storage volume is mounted only into PHP services, never nginx. The maintenance volume contains only `storage/framework/down`; caches, compiled views and other framework state are container-local and are not shared across releases. |
| Runtime processes | The app image runs non-root UID/GID 10001. `worker` runs one `queue:work` with timeout 60 seconds; set Laravel database queue `retry_after=90`. Worker stop grace is 120 seconds. One `scheduler` runs `schedule:work`. Runtime config cache is generated independently at process start; the Artisan/migration path does not require the database before config caching. |
| Secrets | Laravel secrets are read from the read-only mounted `.env` file. PostgreSQL bootstrap password is a Compose file secret. PostgreSQL only reads its password file on initial data-directory initialization; later password changes must be coordinated with the live database and Laravel `.env`. |
| Isolation | Containers use resource limits, rotated JSON logs, dropped Linux capabilities and `no-new-privileges`. Nginx can bind port 80 with only `NET_BIND_SERVICE`; the PHP process runs without root. PostgreSQL stays off proxy and web networks. |

## Reload configuration without changing the release

Do not use raw `docker compose up`, `run` or `restart` for an existing production installation. The controller reads both digests from the same active manifest while holding `state/operation.lock`.

1. As root, prepare replacement files in their destination directories, with protected permissions and the same ownership as the originals (`app.env`: `root:10001`, mode `0640`). Keep protected copies of the known-good originals. Never put secrets on a command line.
2. Acquire an exclusive `flock` on `/opt/apps/barvel/state/operation.lock` (do not delete or replace the lock file). Rename each staged file over its destination on the same filesystem. Do not edit a live bind-mounted file in place. If renaming more than one file, restore already replaced files before releasing the lock if any replacement fails. Release the lock before invoking reload; the controller acquires it again and reads the then-active release. Schedule other production operations outside this maintenance window to keep installation and activation together.
3. Run locally on the server as root:

   ```sh
   /usr/bin/python3 /opt/apps/barvel/control/controller.py reload
   ```

   Reload validates the Compose configuration and active OCI images, stops scheduler and worker, enters maintenance, recreates app/web/worker/scheduler, and checks app/web health and public HTTPS. It does not run migrations, recreate PostgreSQL, or write release metadata.
4. If reload fails after it starts changing containers, check the error and logs; do not assume maintenance was restored if the controller could not confirm it. Correct the configuration or atomically restore the known-good files under the same lock, release it, and rerun reload. A failed preflight does not recreate containers. If an unresolved release transition blocks reload, follow [release recovery](production-deployment.md#operator-commands-and-failure-handling) instead; do not remove the marker or substitute old digests.

Inspect by Compose project and service labels with `docker ps`, `docker inspect`, and `docker logs`; no digest exports are needed for diagnosis. File replacement and activation are not a single transaction. Do not use reload for PostgreSQL credential rotation or database changes.

## Local validation (no VPS access)

Build the local targets, then run the disposable integration smoke:

```sh
docker build --target app -t barvel-infra-app:local .
docker build --target web -t barvel-infra-web:local .
python3 tests/Infrastructure/smoke_runtime.py
```

The smoke creates a uniquely named Compose project, network, database and volumes with synthetic credentials. It migrates only that disposable database, checks HTTP and maintenance across app replacement, checks the image excludes private local artifacts, and removes only its own resources in a `finally` block. It never imports local tenant data or accesses the VPS. A `SMOKE PASS` line and exit zero are required; on failure the logs and nonzero exit remain visible.

## Operator checklist

- [ ] Both release images are pinned to digests from the same release source.
- [ ] `compose.env`, app `.env`, and the PostgreSQL password file exist at the configured paths with restrictive permissions.
- [ ] Bootstrap password and non-superuser Laravel password are separate; database name matches and the app role has schema permissions.
- [ ] `APP_HOST`, `APP_URL`, Caddy's site hostname, `CADDY_TRUSTED_IP`, and `TRUSTED_PROXIES` agree; Caddy connects through `proxy` to `barvel-web:80`.
- [ ] Only nginx is on `proxy`; no service has a host-published port.
- [ ] PostgreSQL, app DB-readiness and nginx `/up` health checks are healthy.
- [ ] Queue tables and migrations are present; queue timeout is 60 and `retry_after` is 90.
- [ ] Persistent named volumes are intact and the nginx image has no private-storage mount.

## Next steps

Build/publish and deployment automation, backup scheduling, server permissions, and the final manual deployment runbook remain separate tasks. This documentation does not authorize contacting the VPS, publishing images, pushing a branch, or performing a production deployment.
