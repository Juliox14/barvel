# Production deployment controller

## Overview

The deployment account is not a Docker member and receives no sudo rule. SSH exposes one root-owned forced-command client, which accepts exactly `status`, `deploy <40-hex-commit> <app-repository@sha256:digest> <web-repository@sha256:digest>`, or `rollback <known-commit>`. It sends a bounded JSON request to `/run/barvel-deploy.sock`; client arguments never choose paths, repositories, commands, environment variables, or Compose files. The root controller loads only `/opt/apps/barvel/config/deploy.json` and uses the root-controlled `/opt/apps/barvel/config/compose.production.yml` and `compose.env`.

The socket is owned by `root:deploy`, mode `0660`. A single `Accept=yes` systemd instance handles one request and exits; the service has a bounded 30-minute start timeout. The controller checks peer credentials (only the configured deploy UID or root), reads one JSON line up to 4096 bytes with a timeout, rejects unknown keys, and runs fixed argv commands without a shell. It passes only a fixed `PATH`, locale, `DOCKER_CONFIG=/opt/apps/barvel/secrets/docker`, and explicitly constructed image/backup variables to subprocesses. Docker registry credentials are available only to root's Docker CLI process; they are not passed into Compose application containers. Config files, their parent directories, and the production state directory must be root-owned and not group/world writable. Install the example JSON as `/opt/apps/barvel/config/deploy.json`, fill in the two fixed GHCR repository prefixes, app hostname and deploy UID, and install it root-owned mode `0600` with protected root-owned parents. Keep the app secrets in their existing protected location; neither controller nor backup places secrets into the release manifests.

The shared state seam for deployment and independent backup scheduling is:

- `/opt/apps/barvel/state/current.json`: active object with exactly `commit`, `app_image`, `web_image`.
- `/opt/apps/barvel/state/releases.json`: newest three distinct successful release objects.
- `/opt/apps/barvel/state/operation.lock`: shared `flock` lock. The deployment controller holds it across deploy/rollback and invokes backup with `BARVEL_OPERATION_LOCK_HELD=1` to prevent recursive locking.
- `/opt/apps/barvel/bin/backup`: fixed backup hook. Before a deploy or rollback it receives candidate `BARVEL_APP_IMAGE`, `BARVEL_WEB_IMAGE`, and `BACKUP_REASON=predeploy` for either operation. No arbitrary SSH client environment is forwarded. The scheduled backup service must take the same lock before operating and may read `current.json` when no candidate refs are present.

T3 supplies the backup hook and scheduler. Until that hook is installed and succeeds, deployment intentionally fails. Backup runs after background work stops and maintenance starts so database and files are quiescent; a backup failure leaves maintenance active and the previous manifest unchanged.

## Deployment and rollback behavior

Before maintenance, the controller validates that both image refs match the configured repository prefixes and digest syntax, pulls both images, checks each `org.opencontainers.image.revision` OCI label against the requested commit, starts PostgreSQL without recreation and waits for its health state. An identical active commit/digest pair is idempotent; reusing a commit with different image digests is rejected.

After preflight it gracefully stops scheduler and worker, enters Laravel maintenance using the shared framework volume, requires a successful encrypted backup, then runs exactly one `artisan migrate --force` through the candidate Artisan service, replaces only `app`, `web`, `worker`, and `scheduler`, waits for app and web health, clears maintenance, and checks both `https://<app_host>/up` and `/login`. Compose commands always use project `barvel` and the fixed root-controlled production Compose/env files. PostgreSQL is never included in app replacement or rollback commands. The first deployment starts PostgreSQL without recreation, runs the candidate Artisan service, and does not stop nonexistent prior app services or run seed/import/reset commands.

The nginx `/up` health check can succeed while Laravel maintenance is active: Laravel's health endpoint is intentionally exempt from maintenance mode. It is a container readiness check, not proof that the public site is serving normally. The controller performs the external HTTPS `/up` smoke request only after Artisan maintenance is cleared. A failed deployment retains the previous manifest and does not auto-rollback after migrations. If a failure occurs after maintenance begins, the controller tries to leave maintenance active and returns an explicit recovery instruction; inspect service health/logs and choose an explicit rollback only after checking schema compatibility.

Rollback accepts only a commit in the successful release history, verifies both immutable refs and revision labels, takes a backup, and switches app/web/worker/scheduler without migrations or `migrate:rollback`. PostgreSQL is untouched. The active pointer and history are updated only after health and smoke checks pass. Each successful release is atomically written and retention keeps the newest three distinct successful releases, including the active rollback target. There is no Docker global prune, volume deletion, or automatic schema rollback.

A rollback is safe only when the current database schema remains compatible with the selected older application image. The operator owns this compatibility decision; a migration may make older code incompatible even when this controller correctly preserves the database and release metadata.

## Manual server installation and SSH hardening

These are operator instructions only. No VPS was contacted and no SSH configuration was changed by this task.

1. Create `/opt/apps/barvel/state` root-owned and non-writable by `deploy`; install the root-owned controller, fixed production configuration, Compose files, and the backup hook at the documented paths. Install the supplied `deploy/control/request` as `/opt/apps/barvel/bin/request` root-owned mode `0755`; it executes `/usr/bin/python3 /opt/apps/barvel/control/client.py` and forwards only the forced-command arguments parsed from `SSH_ORIGINAL_COMMAND` (never evaluate that string in a shell). Keep `/opt/apps/barvel/control`, its files, and all parent directories root-owned and non-writable by `deploy`.
2. Create `/opt/apps/barvel/secrets/docker` root-owned mode `0700`. As root, log in manually using `docker --config /opt/apps/barvel/secrets/docker login ghcr.io`; verify `/opt/apps/barvel/secrets/docker/config.json` is root-owned mode `0600` and contains credentials permitted to pull both fixed repositories. Do not use `/root/.docker`, because the service runs with `ProtectHome=yes`. The controller rejects missing or non-root-only Docker config files before operating. Keep registry credentials out of app env/secrets and never forward them from SSH.
3. Configure systemd with the supplied `deploy/systemd/barvel-deploy.socket` and `barvel-deploy@.service`. Install/enable the socket unit only after the `deploy` group, root config and controller exist. Confirm the socket appears as `root:deploy` mode `0660`; the service is a one-request instance with `TimeoutStartSec=1800`.
4. Store authorized keys centrally in the admin-owned `/etc/ssh/authorized_keys/deploy` file (root-owned, not writable by deploy). In the admin-managed sshd configuration, set `AuthorizedKeysFile /etc/ssh/authorized_keys/%u` and a dedicated block:

   ```sshconfig
   Match User deploy
       ForceCommand /opt/apps/barvel/bin/request
       DisableForwarding yes
       PermitTTY no
       PasswordAuthentication no
   ```

   Keep deploy's login shell executable so sshd can invoke the forced command, but do not grant an unrestricted command path: the forced client accepts only the bounded grammar above. Do not add deploy to the Docker group, add sudo rules, permit forwarding/PTY, or forward client environment variables. Restrict authorized-key administration to server administrators; adding another authorized key must not bypass the forced command because it is imposed by sshd's `Match User` block.
5. Before applying any SSH change, validate it manually with `sshd -t` and inspect the effective settings for `deploy` with `sshd -T -C user=deploy,host=<server>,addr=<operator-address>`. Have an independent admin session and console recovery path. Reload sshd manually only after successful validation and operator approval. There is no automatic SSH config edit or reload in this repository.
6. Verify locally on the server that a deploy SSH request can only report status or submit a valid immutable release, that shell metacharacters and extra arguments are rejected, that no Docker/sudo access is available to `deploy`, and that root can read the state and fixed configs. Confirm the backup scheduler uses the same lock and that secrets remain protected before enabling CI-triggered deploy requests.

## Operator commands and failure handling

Use the root-owned client through SSH; image refs must be the two digests published for the same source commit:

```sh
ssh deploy@<server> status
ssh deploy@<server> 'deploy <40-hex-commit> ghcr.io/<org>/barvel-app@sha256:<64-hex> ghcr.io/<org>/barvel-web@sha256:<64-hex>'
ssh deploy@<server> 'rollback <known-40-hex-commit>'
```

A successful deployment reports the new active commit and refs. Nonzero status reports the failed preflight/deployment phase and recovery guidance. On failure, inspect `systemctl status 'barvel-deploy@*'`, controller journal entries, Compose health state and backup outcome; do not retry blindly if a migration may have run. Keep maintenance active while diagnosing an interrupted transition. A successful explicit rollback reports its selected commit and confirms no migration ran. Verify the public HTTPS `/up` response and application behavior separately before considering traffic restored.

Do not run lifecycle tenant commands, seeds, data imports, destructive cleanup, global Docker pruning, or PostgreSQL recreation through this interface. Tenant data transfer and backup/restore are independent manual operations.
