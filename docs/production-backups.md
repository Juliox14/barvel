# Production backups

## Status and contract

The provider is **pending**. No repository, credentials, or remote backup currently exists, and local tests did not contact Docker, PostgreSQL, or restic. The timer below describes the intended production cadence only. Backups fail closed until an operator selects and configures an encrypted off-site repository; local plaintext staging is not reported as a successful backup.

The root-only host orchestrator is installed as `/opt/apps/barvel/bin/backup`; its production entry point refuses to run unless effective UID is root. It calls `/usr/bin/docker` and `/usr/bin/restic` with argument arrays (never a shell). Restic is a manually installed host prerequisite, not a project dependency. Root owns `/opt/apps/barvel/config/backup.json`, `/opt/apps/barvel/config/compose.production.yml`, `/opt/apps/barvel/config/compose.env`, the relevant parent directories, and `/opt/apps/barvel/secrets/restic.env`. Security-sensitive files and every parent directory must be root-owned, contain no symlinks, and not be group/world-writable. Use mode `0600` for backup/restic config and credentials; the app environment may be root-owned `root:10001` mode `0640` for its intended read access. Create `/opt/apps/barvel/backups` as root-owned mode `0700`. Copy the templates from `deploy/templates/`, then fill database identity from the root-controlled Compose configuration. The provider flag must remain `false` until repository, encryption password file, and provider credentials have been manually configured. Do not commit real credentials.

Install the backup script and units as root, preserving restrictive permissions, and reload/enable the timer only after configuring the provider:

```sh
install -o root -g root -m 0750 deploy/backup/backup.py /opt/apps/barvel/bin/backup
install -o root -g root -m 0644 deploy/systemd/barvel-backup.service /etc/systemd/system/barvel-backup.service
install -o root -g root -m 0644 deploy/systemd/barvel-backup.timer /etc/systemd/system/barvel-backup.timer
systemctl daemon-reload
systemctl enable --now barvel-backup.timer
systemctl list-timers barvel-backup.timer
```

Restic's `XDG_CACHE_HOME` is fixed under `/opt/apps/barvel/backups/cache`, inside the service's writable sandbox, not under `/root` (which `ProtectHome` hides). Create it root-owned mode `0700` during server preparation. Install Python 3 and restic manually on the host before enabling. Keep restic environment credentials in the root-only environment file. Supported variables are `RESTIC_*` plus provider-specific `AWS_*`, `B2_*`, `AZURE_*`, or `GOOGLE_*` values. Set `RESTIC_REPOSITORY` and `RESTIC_PASSWORD_FILE`; the password file must be a regular non-symlink file. Never put secrets in arguments, output, or repository templates. Restic must not initialize a repository automatically: initialize the selected remote repository manually and verify its access before setting `provider_configured` true. The backup program only backs up after provider configuration is explicitly enabled.

## Scheduled and pre-deploy operation

`barvel-backup.timer` runs at **00:00, 06:00, 12:00, and 18:00 UTC** (`Persistent=true`, up to five minutes randomized delay). Each run takes the same `/opt/apps/barvel/state/operation.lock` exclusive flock as deployment. Lock contention fails the run; it is retried at the next scheduled time or by an operator after checking the active operation. The service is root-only, rate-limits journal messages, and uses a private temporary directory; configure the host journal's disk-size retention limit as part of server hardening.

The backup captures a PostgreSQL custom-format dump using the configured fixed database and user, plus a read-only tar stream from the `barvel_app_storage` volume using the app image digest in the root-owned current release manifest. The temporary container has no network, is read-only, drops all capabilities, runs as UID/GID 10001, and receives only a read-only volume mount. It has no Docker socket mount. A small fixed allowlist of root Compose/config files and app/PostgreSQL secret files is additionally archived when present; symlinks are refused. Restic encrypts and uploads all selected files. `RESTIC_*` repository credentials/password files themselves are deliberately excluded so the backup does not place the key needed to decrypt itself in that repository.

The deployment controller's pre-deploy backup hook must invoke the same installed executable with a sanitized, trusted environment containing `BARVEL_OPERATION_LOCK_HELD=1`, `BACKUP_REASON=predeploy`, and the controller-validated immutable `BARVEL_RELEASE_APP_IMAGE` and `BARVEL_RELEASE_WEB_IMAGE` digests. It already holds the shared operation lock, so this path must not acquire it again. The broker must construct this environment itself; it must never forward caller-controlled environment values. The backup program rejects lock bypass without the predeploy reason and both digest references. For an existing release, the hook receives the current pair; only first deploy uses the candidate pair. Scheduled backups acquire the shared lock before reading the current root-owned manifest and fail closed on an unfinished release transition. Release metadata is included in the protected host archive when present. A pre-deploy backup error is fatal and must prevent deployment; in particular, provider-not-configured is an error, not a local-backup success.

A PostgreSQL dump is consistent as a database snapshot. The database and live file volume are not captured atomically with one another while traffic continues; scheduled backup is best-effort with respect to their cross-resource relationship. For a cross-consistent recovery point, put the application in maintenance and quiesce writes before taking an operator-coordinated database-and-files snapshot. Interrupted uploads and failed backup/check/retention operations return nonzero. Failed runs retain private mode-0700 plaintext staging for operator investigation; inspect it promptly and remove it only after confirming no process uses it and the remote snapshot status. Successful runs remove the plaintext staging only after restic upload, check, and retention commands succeed.

Restic runs a basic repository check and then applies retention to snapshots tagged `barvel`, grouping by stable `host,tags` rather than random staging paths. It keeps all snapshots within 24 hours (preserving the six-hour points), then 7 daily, 4 weekly, and 3 monthly. `forget` is tag-scoped and does not run repository-wide prune. For a dedicated repository only, an operator may manually reclaim unreferenced data after reviewing the impact with `restic forget --tag barvel --group-by host,tags --keep-within 24h --keep-daily 7 --keep-weekly 4 --keep-monthly 3 --prune`. Do not run that prune command in a shared repository without a deliberate repository-wide review. This command does not certify recoverability. Monitor `barvel-backup.service` exit status and journal output, and alert on failures/missed timer runs without printing environment contents.

## Isolated restore drill

A restic snapshot listing or `check` is not proof that a database or file restore works. Schedule a restore drill in an isolated host/test environment and record the snapshot ID, result, and elapsed time. Never point the commands below at production data or production volumes. Install compatible PostgreSQL 16 client/server tools and restic, prepare an empty isolated PostgreSQL instance and a new isolated storage directory, then restore selected snapshot paths to a private temporary directory:

```sh
restic snapshots --tag barvel
restic restore SNAPSHOT_ID --target /secure/restore-test
pg_restore --list /secure/restore-test/path/to/postgres.dump
createdb --host 127.0.0.1 --port TEST_PORT --username TEST_USER barvel_restore_test
pg_restore --host 127.0.0.1 --port TEST_PORT --username TEST_USER --dbname barvel_restore_test --no-owner --no-privileges /secure/restore-test/path/to/postgres.dump
mkdir -m 0700 /secure/restore-test/app-storage
 tar -xf /secure/restore-test/path/to/app-storage.tar -C /secure/restore-test/app-storage
```

Use a disposable local cluster/port and a newly created empty test database and directory. Do not run `pg_restore --clean`, do not target a production host/database, and do not attach this directory to the production volume. The `--no-owner --no-privileges` options avoid applying source ownership/ACLs to the isolated test; handle required role recreation explicitly in a separate test setup. Validate schema/data counts through the application or approved test fixtures without exposing row data in logs. Verify representative private files, permissions, and application-level access. Treat protected host config/secrets as highly sensitive even inside the encrypted repository. Keep a separate secure recovery path for the restic credentials, since those are intentionally not included in the repository.

## Manual server checklist

- [ ] Select the off-site provider and configure access, encryption password storage, network policy, and repository lifecycle; provider remains pending until then.
- [ ] Install root-owned files/parents with restrictive ownership and permissions; verify exact Compose service names, database identity, volume name, image manifest, and restic binary path.
- [ ] Initialize the remote repository explicitly once, then set `provider_configured: true` only after a manual encrypted upload/list/check verification.
- [ ] Confirm deploy broker supplies only validated pre-deploy environment values and the shared-lock bypass cannot be requested by `deploy` or another untrusted caller.
- [ ] Enable the timer, inspect its exact UTC cadence, run a controlled backup, and verify an encrypted remote snapshot (not merely a staging directory).
- [ ] Perform and document an isolated PostgreSQL 16 and files restore drill before relying on the recovery plan; repeat periodically and after provider/configuration changes.
