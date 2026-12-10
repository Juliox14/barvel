# Production deployment controller

## Overview

The deployment account is not a Docker member and receives no sudo rule. SSH exposes one root-owned forced-command client, which accepts exactly `status`, `deploy <40-hex-commit> <app-repository@sha256:digest> <web-repository@sha256:digest>`, or `rollback <known-commit>`. It sends a bounded JSON request to `/run/barvel-deploy.sock`; client arguments never choose paths, repositories, commands, environment variables, or Compose files. The root controller loads only `/opt/apps/barvel/config/deploy.json` and uses the root-controlled `/opt/apps/barvel/config/compose.production.yml` and `compose.env`.

The socket is owned by `root:deploy`, mode `0660`. A single `Accept=yes` systemd instance handles one request and exits; the service has a bounded 30-minute start timeout. The controller checks peer credentials (only the configured deploy UID or root), reads one JSON line up to 4096 bytes with a timeout, rejects unknown keys, and runs fixed argv commands without a shell. It passes only a fixed `PATH`, locale, `DOCKER_CONFIG=/opt/apps/barvel/secrets/docker`, and explicitly constructed image/backup variables to subprocesses. Docker registry credentials are available only to root's Docker CLI process; they are not passed into Compose application containers. Config files, their parent directories, and the production state directory must be root-owned and not group/world writable. Install the example JSON as `/opt/apps/barvel/config/deploy.json`, fill in the two fixed GHCR repository prefixes, app hostname and deploy UID, and install it root-owned mode `0600` with protected root-owned parents. Keep the app secrets in their existing protected location; neither controller nor backup places secrets into the release manifests.

The shared state seam for deployment and independent backup scheduling is:

- `/opt/apps/barvel/state/current.json`: active object with exactly `commit`, `app_image`, `web_image`.
- `/opt/apps/barvel/state/releases.json`: newest three distinct successful release objects.
- `/opt/apps/barvel/state/operation.lock`: shared `flock` lock. The deployment controller holds it across deploy/rollback/reload and invokes backup with `BARVEL_OPERATION_LOCK_HELD=1` to prevent recursive locking.
- `/opt/apps/barvel/bin/backup`: fixed backup hook. Before a deploy or rollback it receives the active `BARVEL_RELEASE_APP_IMAGE` and `BARVEL_RELEASE_WEB_IMAGE` and `BACKUP_REASON=predeploy` (on first deploy only, the candidate pair is used). No arbitrary SSH client environment is forwarded. The scheduled backup service must take the same lock before operating and reads `current.json` only after taking the lock.

- `/opt/apps/barvel/state/release-transition.json`: durable pending-release marker, written before changing app services and cleared after release state has been recorded. It is not an active image source. Scheduled backup and reload refuse to run while it exists.

The backup hook and scheduler are required. Until that hook is installed and succeeds, deployment intentionally fails. Backup runs after background work stops and maintenance starts so database and files are quiescent; a backup failure leaves maintenance active and the previous manifest unchanged.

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

For an existing installation, use the [VPS upgrade and reversal procedure](#upgrade-an-existing-vps). Configuration-only changes use the [root-local reload procedure](production-runtime.md#reload-configuration-without-changing-the-release); this is not an SSH forced command.

Use the root-owned client through SSH; image refs must be the two digests published for the same source commit:

```sh
ssh deploy@<server> status
ssh deploy@<server> 'deploy <40-hex-commit> ghcr.io/<org>/barvel-app@sha256:<64-hex> ghcr.io/<org>/barvel-web@sha256:<64-hex>'
ssh deploy@<server> 'rollback <known-40-hex-commit>'
```

A successful deployment reports the new active commit and refs. Nonzero status reports the failed preflight/deployment phase and recovery guidance. On failure, inspect `systemctl status 'barvel-deploy@*'`, controller journal entries, Compose health state and backup outcome; do not retry blindly if a migration may have run. Keep maintenance active while diagnosing an interrupted transition. A successful explicit rollback reports its selected commit and confirms no migration ran. Verify the public HTTPS `/up` response and application behavior separately before considering traffic restored.

An interrupted release can leave updated containers with the previously confirmed manifest. Do not clear the marker by hand. If a release is already recorded, recover with an explicit rollback to a known compatible release (including the recorded current release); after recovery the marker is cleared. If no first release was recorded, inspect the database and migration state before explicitly retrying the exact original commit and digest pair. A crash during manifest recording can also leave recording partially completed; inspect both state files and the journal rather than inferring the running version from history alone.

Do not run lifecycle tenant commands, seeds, data imports, destructive cleanup, global Docker pruning, or PostgreSQL recreation through this interface. Tenant data transfer and backup/restore are independent manual operations.

## Upgrade an existing VPS

Run these steps **only in an approved window**, in a dedicated root Bash session on the VPS. Pause CI delivery and notify other operators not to start manual deploy, rollback, reload, or backup. Have the reviewed revision staged on the VPS; do not build images, deploy a new release, or edit application configuration in this window. Record whether the deployment socket and backup timer were active; start only the previously active units when finished.

1. **Drain operations and take a backup before changing anything.** Stop the two triggers, not their running services:

   ```bash
   systemctl is-active barvel-deploy.socket barvel-backup.timer
   systemctl stop barvel-deploy.socket barvel-backup.timer
   systemctl list-units --all --state=activating,active,deactivating \
     'barvel-deploy@*.service' barvel-backup.service
   ```

   Wait for the listing to contain no service instances; check their final results and the journal before proceeding. Do not kill a running deploy or backup. Run `/opt/apps/barvel/bin/backup` and require exit zero and a verified encrypted snapshot; the executable takes the lock itself. On any error, stop and diagnose before installing.

2. **Record the live state and verify it matches the manifest.** Start this block in the same Bash session; set `SRC` to the absolute path of the staged, reviewed checkout. Nothing reads or changes application credential values.

   ```bash
   set -euo pipefail
   umask 077
   ROOT=/opt/apps/barvel
   SRC=/absolute/path/to/reviewed-checkout
   test ! -e "$ROOT/state/release-transition.json"
   WORK=$(mktemp -d "$ROOT/state/controller-upgrade.XXXXXX")
   printf 'Keep this recovery directory: %s\n' "$WORK"
   cp -p -- "$ROOT/state/current.json" "$ROOT/state/releases.json" "$WORK/"

   services() {
     docker ps -q --filter label=com.docker.compose.project=barvel \
       --filter "label=com.docker.compose.service=$1"
   }
   assert_runtime() {
     local app_ref web_ref service ids expected
     app_ref=$(/usr/bin/python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["app_image"])' "$WORK/current.json")
     web_ref=$(/usr/bin/python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["web_image"])' "$WORK/current.json")
     for service in app web worker scheduler; do
       ids=$(services "$service")
       test -n "$ids" && [[ "$ids" != *$'\n'* ]] || return 1
       expected=$app_ref
       if [[ "$service" == web ]]; then expected=$web_ref; fi
       [[ "$(docker inspect --format '{{.Config.Image}}' "$ids")" == "$expected" ]] || return 1
     done
   }
   assert_runtime
   PG_ID=$(services postgres)
   test -n "$PG_ID" && [[ "$PG_ID" != *$'\n'* ]]
   docker inspect --format '{{json .Mounts}}' "$PG_ID" > "$WORK/postgres-mounts.json"
   stat -c '%d %i %s %a %u %g %y' "$ROOT/secrets/app.env" \
     "$ROOT/secrets/postgres-password" > "$WORK/secret-metadata"
   ```

   If the live images differ from `current.json` (including an existing mixed Laravel/Nginx release), do **not** run reload. Resolve the incident with the existing controller and an explicit schema-compatible release recovery before restarting this procedure. Do not edit the manifest to match unverified containers.

3. **Install the three coupled files and remove static image keys under the existing lock.** Proceed only after step 2 succeeds; retain `WORK` with its original copies. Each replace is atomic on its own filesystem. The stopped triggers and exclusive lock prevent other supported operations from observing a mixed installation. The four replacements are not a filesystem transaction; on any interruption, use the reversal below before re-enabling operations.

   ```bash
   atomic_install() {
     local output_tmp
     output_tmp=$(mktemp "${2}.upgrade.XXXXXX")
     install -o root -g root -m "$3" -- "$1" "$output_tmp"
     sync -f "$output_tmp"
     mv -fT -- "$output_tmp" "$2"
     sync -f "$(dirname -- "$2")"
   }
   strip_image_keys() {
     awk '!/^[[:space:]]*(export[[:space:]]+)?BARVEL_(RELEASE_)?(APP|WEB)_IMAGE([[:space:]]*[:=]|[[:space:]]*$)/' "$1"
   }
   (
     flock -x 9
     test ! -e "$ROOT/state/release-transition.json"
     cmp -s "$WORK/current.json" "$ROOT/state/current.json"
     cp -p -- "$ROOT/control/controller.py" "$ROOT/bin/backup" \
       "$ROOT/config/compose.production.yml" "$ROOT/config/compose.env" "$WORK/"
     strip_image_keys "$WORK/compose.env" > "$WORK/compose.env.clean"
     # Remove the legacy fallback before switching any image consumers.
     atomic_install "$WORK/compose.env.clean" "$ROOT/config/compose.env" 0600
     atomic_install "$SRC/deploy/control/controller.py" "$ROOT/control/controller.py" 0644
     atomic_install "$SRC/deploy/backup/backup.py" "$ROOT/bin/backup" 0755
     atomic_install "$SRC/deploy/compose.production.yml" "$ROOT/config/compose.production.yml" 0644
   ) 9>>"$ROOT/state/operation.lock"
   ```

   Do not replace `app.env`, passwords, Docker or Restic credentials, systemd units, state files, or volumes. Keep the new interpolation names out of `compose.env` and out of operator shell profiles.

4. **Validate before reopening delivery.** The root-local reload takes the lock again; run it outside the installation lock. Expect brief app maintenance. A successful reload checks both public HTTPS endpoints and reports the same commit and digest pair. Verify the four running service refs, unchanged state files, original PostgreSQL container and mounts, and unchanged secret file metadata. Then test the new scheduled-backup entry point and require an encrypted snapshot before restarting the triggers.

   ```bash
   /usr/bin/python3 "$ROOT/control/controller.py" reload
   assert_runtime
   cmp -s "$WORK/current.json" "$ROOT/state/current.json"
   cmp -s "$WORK/releases.json" "$ROOT/state/releases.json"
   test "$(services postgres)" = "$PG_ID"
   docker inspect --format '{{json .Mounts}}' "$PG_ID" | cmp - "$WORK/postgres-mounts.json"
   stat -c '%d %i %s %a %u %g %y' "$ROOT/secrets/app.env" \
     "$ROOT/secrets/postgres-password" | cmp - "$WORK/secret-metadata"
   "$ROOT/bin/backup"
   # Start only the units recorded as active, then resume CI delivery.
   # systemctl start barvel-deploy.socket barvel-backup.timer
   ```

### Reverse a failed VPS upgrade

Keep the triggers stopped. If the failure was after container recreation started, check the controller's maintenance result and service logs. The image pair has not changed; do not run migrations, restore state/dumps, clear a release marker, or run raw Compose to try to recover. If maintenance is active, leave it in place until recovery is ready. When possible, correct the host-file problem and rerun the new controller's `reload`, then repeat step 4.

If the host tooling must be reverted, use the retained root-only recovery directory and the helpers from step 3 (set `ROOT` and `WORK` explicitly if using a new shell). Refuse this reversal if a release transition exists or either release file changed; diagnose it before continuing. **Do not reinstall the old static digests.** The previous Compose file still requires `BARVEL_APP_IMAGE` and `BARVEL_WEB_IMAGE`, but the previous controller and backup set both in their subprocess environments, independently of `compose.env`. This is why the restored rollback and backup commands work with the cleaned file, while direct Compose without image variables remains blocked.

```bash
(
  flock -x 9
  test ! -e "$ROOT/state/release-transition.json"
  cmp -s "$WORK/current.json" "$ROOT/state/current.json"
  cmp -s "$WORK/releases.json" "$ROOT/state/releases.json"
  atomic_install "$WORK/compose.env.clean" "$ROOT/config/compose.env" 0600
  atomic_install "$WORK/controller.py" "$ROOT/control/controller.py" 0644
  atomic_install "$WORK/backup" "$ROOT/bin/backup" 0755
  atomic_install "$WORK/compose.production.yml" "$ROOT/config/compose.production.yml" 0644
) 9>>"$ROOT/state/operation.lock"
```

If the failed upgrade did not change running services, verify the state and live refs again and run the restored backup. If it left maintenance on or partially replaced services, keep CI and the timer paused. After checking database compatibility, temporarily start only the deployment socket and use the restored controller's explicit `rollback <recorded-current-commit>` through the restricted SSH client. That command uses the current pair, takes a backup and does not run migrations. Verify the application, image refs, PostgreSQL and protected files again before resuming operations. If recovery fails, leave delivery paused and escalate with the journal and state evidence; do not restore secrets or database data as part of this tooling reversal.
