# Production operations

This is a manually executed server preparation and operations checklist for Barvel. The GitHub workflow builds and deploys only after CI succeeds on `main`; it does not provision the VPS, configure the shared Caddy instance, initialize production tenant data, or configure an offsite backup provider. Do not connect to the VPS or run these steps as part of local validation.

Related plans and implementation handoffs:

- [Production runtime](production-runtime.md)
- [Deployment and rollback controller](production-deployment.md)
- [Backups and restore](production-backups.md)
- [Tenant lifecycle plan](tenant-lifecycle-plan.md)

## Preconditions before the first deployment

1. Review the audited runtime, Compose, deployment-controller, and backup files and follow the named files and commands in their linked runbooks before server execution.
2. Confirm the VPS is supported and already has Docker Engine and the Compose plugin. The application does not install or manage the shared Docker host, Caddy, or the external `proxy` network.
3. Identify the exact IPv4/IPv6 address that Caddy uses to connect to the application container on `proxy`. Put that same address in the nginx allowlist (`CADDY_TRUSTED_IP`) and the app environment's `TRUSTED_PROXIES`. These values must agree; if Caddy's address changes, update both and redeploy. Do not use `*`, a broad network, or a guessed address.
4. Prepare the GitHub `production` Environment with deployment branches limited to `main`. Set `PRODUCTION_HOST`, `PRODUCTION_USER`, and optional `PRODUCTION_PORT` (default `22`). Store `PRODUCTION_SSH_PRIVATE_KEY` and administrator-verified `PRODUCTION_SSH_KNOWN_HOSTS` as Environment secrets. Pin the known-host key out-of-band; never use `ssh-keyscan` as trust establishment.
5. Configure a working, encrypted offsite backup provider and test restore before the first deployment. Provider selection is pending. The deployment controller is expected to fail closed if required backup readiness is absent; do not bypass that check.
6. Confirm the existing shared Caddy service and external `proxy` network are healthy. Do not recreate, replace, or alter the shared proxy as part of this application's setup.

## Manual server preparation

Run these operations as an administrator during an approved maintenance window, after reviewing the exact handoff files. The commands below describe directory and permission intent; do not paste production secrets into shell history or the repository.

- Create the required directories explicitly. Run these commands as the administrator (root context), never as `deploy`. Public executable parents must remain traversable by `deploy`; configuration, state, backup and secret directories must not be readable by that account:

  ```sh
  install -d -o root -g root -m 0755 /opt/apps/barvel /opt/apps/barvel/bin /opt/apps/barvel/control /opt/apps/barvel/docs
  install -d -o root -g root -m 0700 /opt/apps/barvel/config /opt/apps/barvel/secrets /opt/apps/barvel/state /opt/apps/barvel/backups
  install -d -o root -g root -m 0700 /opt/apps/barvel/backups/cache /opt/apps/barvel/secrets/docker
  ```

  Confirm `/opt` and `/opt/apps` are root-owned and not group/world writable too; the privileged controller checks all configuration parents. The private backup cache path is required under both systemd sandboxes; do not use `/root/.cache`.
- Copy the audited runtime/config templates using explicit ownership and modes; review the resolved values before starting services:

  ```sh
  install -o root -g root -m 0644 deploy/compose.production.yml /opt/apps/barvel/config/compose.production.yml
  install -o root -g root -m 0600 deploy/templates/compose.env.example /opt/apps/barvel/config/compose.env
  install -o root -g 10001 -m 0640 deploy/templates/app.env.example /opt/apps/barvel/secrets/app.env
  install -o root -g root -m 0600 deploy/templates/deploy.json.example /opt/apps/barvel/config/deploy.json
  install -o root -g root -m 0600 deploy/templates/backup.json.example /opt/apps/barvel/config/backup.json
  install -o root -g root -m 0600 deploy/templates/restic.env.example /opt/apps/barvel/secrets/restic.env
  ```

  Fill real values only through a protected server-side editor or secret-management procedure; never put them in command arguments, shell history, CI, or repository files. Compose and systemd unit files are `root:root`, mode `0644`; controller/backup JSON and secret files are `root:root`, mode `0600`. Never allow `deploy` to edit config, executable controller, or service files.
- Create the populated app environment file directly on the server from the reviewed template. It is owned by `root:10001`, mode `0640`, and contains real secrets only on the server. Set `APP_ENV=production`, `APP_URL=https://barvel.jcas.tech`, `APP_HOST=barvel.jcas.tech`, `SESSION_COOKIE=barvel_session`, `SESSION_SECURE_COOKIE=true`, and the exact Caddy IP in both `CADDY_TRUSTED_IP` and `TRUSTED_PROXIES`. Leave `SESSION_DOMAIN` unset for a host-only cookie. Keep `CACHE_STORE=database` as required by the shared scheduler/database-lock design. Do not use a shared broad proxy trust setting.
- Create the PostgreSQL bootstrap password file as a root-owned mode `0600` secret. Set Compose `PG_USERNAME=barvel_bootstrap`; this bootstrap account is not the Laravel runtime account. In the protected app environment, set `DB_USERNAME=barvel` and a distinct `DB_PASSWORD`. The app password must not reuse `PG_PASSWORD_FILE`.
- After starting PostgreSQL but **before the first controller deployment**, create the least-privilege application role interactively as the bootstrap administrator. The current Compose template uses `PG_DATABASE=barvel`; never place either password in command arguments or logs:

  ```sh
  # First install only: supply the two published digests of the first release.
  BARVEL_RELEASE_APP_IMAGE='<app-repository@sha256:digest>' \
  BARVEL_RELEASE_WEB_IMAGE='<web-repository@sha256:digest>' \
    docker compose --project-name barvel --env-file /opt/apps/barvel/config/compose.env \
      -f /opt/apps/barvel/config/compose.production.yml up -d --no-recreate --wait postgres
  docker exec -it "$(docker ps -q --filter label=com.docker.compose.project=barvel --filter label=com.docker.compose.service=postgres)" \
    psql --username barvel_bootstrap --dbname barvel
  ```

  At the interactive `psql` prompt, create the role, set its password with `\password` (which prompts without a password on the SQL command line), then grant only application database/schema access:

  ```sql
  CREATE ROLE barvel LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION;
  \password barvel
  GRANT CONNECT ON DATABASE barvel TO barvel;
  GRANT USAGE, CREATE ON SCHEMA public TO barvel;
  ```

  If `PG_DATABASE` is deliberately changed, use its configured value consistently in the `psql` connection and `GRANT`. Set the prompted application password as `DB_PASSWORD` in the protected app environment. Migrations run as `barvel` and own the tables they create; migrations do not create production roles. The backup template already sets `database_user` to `barvel`, which owns the application tables; do not assume the bootstrap superuser is the backup/application account. Provision the exact root-only Docker credential file required by the controller (Docker writes its JSON format; do not hand-edit or commit it):

  ```sh
  docker --config /opt/apps/barvel/secrets/docker login ghcr.io
  chown root:root /opt/apps/barvel/secrets/docker/config.json
  chmod 0600 /opt/apps/barvel/secrets/docker/config.json
  stat -c '%U:%G %a %n' /opt/apps/barvel/secrets/docker /opt/apps/barvel/secrets/docker/config.json
  ```

  Enter the GHCR username and read-only package token at the interactive prompts, never in command arguments. Expected ownership/modes are `root:root 700` for the directory and `root:root 600` for `config.json`. The file must authorize pulls from the same owner/barvel-app and owner/barvel-web repositories published by the workflow. Do not use `/root/.docker` (hidden by `ProtectHome=yes`) or the workflow's publish token. Do not include any of these secrets in logs.
- Install the reviewed controller and systemd files from the named repository paths (verify the destination paths and ownership in [deployment controller](production-deployment.md)):

  ```sh
  install -o root -g root -m 0755 deploy/control/controller.py /opt/apps/barvel/control/controller.py
  install -o root -g root -m 0755 deploy/control/client.py /opt/apps/barvel/control/client.py
  install -o root -g root -m 0755 deploy/control/request /opt/apps/barvel/bin/request
  install -o root -g root -m 0644 deploy/systemd/barvel-deploy.socket /etc/systemd/system/barvel-deploy.socket
  install -o root -g root -m 0644 deploy/systemd/barvel-deploy@.service /etc/systemd/system/barvel-deploy@.service
  install -o root -g root -m 0750 deploy/backup/backup.py /opt/apps/barvel/bin/backup
  install -o root -g root -m 0644 deploy/systemd/barvel-backup.service /etc/systemd/system/barvel-backup.service
  install -o root -g root -m 0644 deploy/systemd/barvel-backup.timer /etc/systemd/system/barvel-backup.timer
  ```

  The installed root-owned request wrapper at `/opt/apps/barvel/bin/request` is supplied in `deploy/control/request`; it must invoke the fixed Python client and safely pass only the forced-command arguments. Install and review the `deploy/templates/deploy.json.example`, `deploy/templates/backup.json.example`, `deploy/templates/compose.env.example`, and `deploy/templates/restic.env.example` as appropriate. Never install example credentials as real secrets. Enable units only after reviewing privilege boundaries, backup readiness, and documented operator checks. Backup scheduling is every six hours; the provider remains a mandatory pre-deployment dependency.
- Configure the restricted `deploy` SSH key to invoke only the root-owned `/opt/apps/barvel/bin/request` forced command. The account has no Docker group membership, sudo, general shell, port forwarding, agent forwarding, PTY, or SFTP access. Use the controller's exact bounded `status`, `deploy`, and `rollback` commands documented in [deployment controller](production-deployment.md); do not grant a general remote shell or Compose upload path.

## Caddy and trusted proxy boundary

The shared Caddy instance is external and is not changed automatically. An administrator must review and apply the Caddy site configuration using the `barvel-web:80` upstream on the existing external `proxy` network. The named virtual host must accept only `barvel.jcas.tech`, set canonical forwarded HTTPS, host, and port values, and pass traffic only through the intended proxy network. Confirm that nginx accepts traffic only from the exact Caddy peer IP and that Laravel's `TRUSTED_PROXIES` contains that same peer. The PHP request peer address should therefore be the Caddy IP forwarded through nginx, not a client-supplied value.

Do not assume the Caddy IP is static. Reconfirm it after proxy/network maintenance and update the app environment and nginx allowlist together if it changes. Never trust forwarded headers from other peers.

### Cloudflare client-IP prerequisite (external platform owner)

Full (strict) validates TLS to the origin; it does not establish trusted client-IP headers. With the usual appended `X-Forwarded-For` chain, trusting only Caddy in Laravel can otherwise report the Cloudflare edge as the client and collapse login rate limits across users.

Before activation, the Caddy owner must validate its installed version and configure **only the current official Cloudflare proxy ranges** as upstream trusted proxies, parse the forwarded chain right-to-left, and send Barvel a single canonical, validated client IP. For Caddy 2.8+, the following is an operator-reviewed outline, not an application-managed configuration or a paste-ready file:

```caddyfile
# Merge into the existing owner-managed global servers block; do not replace
# unrelated projects' options. Replace the placeholder with reviewed CIDRs.
{
    servers {
        trusted_proxies static <CURRENT_REVIEWED_CLOUDFLARE_CIDRS>
        trusted_proxies_strict
    }
}

barvel.jcas.tech {
    reverse_proxy barvel-web:80 {
        header_up X-Forwarded-For {client_ip}
    }
}
```

Get the authoritative ranges from Cloudflare's published IP list, not guessed private networks. Caddy's documented `client_ip` parser ignores forwarded values from an untrusted direct peer; the `header_up` override replaces, rather than appends, the value passed to this app. Do not forward a raw client-supplied `CF-Connecting-IP` as a trusted identity. Keep Laravel's trusted peer and nginx allowlist restricted to Caddy's exact Docker IP, not the Cloudflare ranges.

The platform owner must validate the merged Caddy configuration and test legitimate Cloudflare traffic plus direct-origin/spoofed forwarded-header requests before enabling deployment. Confirm the resulting client IP in existing access/security logs without exposing cookies or adding a public debug endpoint. This external configuration has **not** been changed or verified from this repository.

References: [Caddy trusted proxies and strict parsing](https://caddyserver.com/docs/caddyfile/options#trusted-proxies), [reverse proxy header overrides](https://caddyserver.com/docs/caddyfile/directives/reverse_proxy#headers), and [Cloudflare IP ranges](https://www.cloudflare.com/ips/).

## First release and routine operation

- Merge only through the protected `main` branch. CI runs the SQLite Laravel suite, existing Node test files/build, Python infrastructure tests, Compose config validation with disposable fake values, and a separate PostgreSQL 16 concurrency-test job.
- On a successful `main` push, the workflow builds `app` and `web` targets from the exact `github.sha`, labels both with `org.opencontainers.image.revision`, publishes to GHCR, and hands full image digests to the production job. The deploy job has no package-write permission and uses the protected `production` Environment and pinned known-hosts secret.
- Before allowing the first deploy job, complete and record the server-side backup readiness and restore drill. Keep the provider's missing configuration as a hard deployment stop.
- Follow the deployment writer's manual readiness, first-release, smoke, maintenance, and rollback steps. **No zero-downtime guarantee is made**; the approved design includes a brief maintenance window. Retain the three most recent valid releases. Roll back only to a release whose schema remains compatible; rollback does not automatically reverse migrations.
- For configuration-only changes, use [locked config reload](production-runtime.md#reload-configuration-without-changing-the-release); never store digests in `compose.env` or start existing app services with raw Compose.
- Perform and document a smoke check after initial installation and every production change, then complete the isolated restore drill in the backup runbook before declaring production ready.
- Never run tenant seeding, import/export, reset, or delete actions in CI or the deployment pipeline. The Los Muchachos selective tenant import and all tenant lifecycle operations remain manual and separately approved, as described in the lifecycle plan.

## Rollback and incident readiness

The root/operator rollback procedure is manual SSH only and must follow the controller handoff. CI exposes no arbitrary rollback input and provides no general remote command path. Before rollback, verify the selected release's schema compatibility, current backup status, and exact app/web digests. Preserve deployment logs without credentials. If offsite backup readiness, digest validation, or host-key validation fails, stop and resolve the issue rather than bypassing the guard.
