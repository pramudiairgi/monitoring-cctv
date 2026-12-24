# Deployment Guide

## Overview

- **Development:** `compose.yaml` runs `init` (migrations), `app`, `queue`, `scheduler`, `vite`, `db`, and `mailpit`.
- **Production:** `compose.prod.yaml` runs `init` (clear/migrate/warm caches), `app` (PHP-FPM),
  `queue`, `scheduler`, `nginx`, and `db`. Images are built by GitHub Actions and published
  to GHCR (`ghcr.io/pramudiairgi/monitoring-cctv` and `...-nginx`), then pulled by the VPS.
- **HTTPS:** `compose.prod.https.yaml` adds port 443 and mounts the host certificate directory.
  `deploy/deploy.sh` includes this override automatically when
  `NGINX_TEMPLATE=https.conf.template` in `.env`, and verifies HTTPS plus the HTTP→HTTPS redirect.
- **Redis is not used.** Cache, sessions, and queues all use PostgreSQL (`database` drivers).

## Local Development (Docker)

Requirements: Docker Engine (or Docker Desktop) with the Compose v2 plugin.

```bash
cp .env.example .env
docker compose build

# Generate APP_KEY into the host-mounted .env
docker compose run --rm --no-deps app php artisan key:generate

# Start everything (the init service applies migrations first)
docker compose up -d

# Optional: dev sample data
docker compose exec app php artisan db:seed --force
```

URLs:

| Service  | URL                        |
| -------- | -------------------------- |
| App      | http://localhost:8000      |
| Vite HMR | http://localhost:5173      |
| Mailpit  | http://localhost:8025      |
| Postgres | `127.0.0.1:5431` (host)    |

Notes:

- The app containers connect to Postgres at `db:5432`; port `5431` is only the host mapping
  (avoids clashing with a native PostgreSQL on `5432`).
- If your host UID/GID is not `1000`, add these to `.env` to avoid permission errors on
  mounted files:
  ```env
  DOCKER_UID=1001
  DOCKER_GID=1001
  ```
- To open the app from another device on your LAN, set all three values in `.env` and
  restart the stack (Compose passes `APP_URL` to the Vite container so CORS allows it):
  ```env
  APP_URL=http://192.168.1.10:8000
  VITE_ORIGIN=http://192.168.1.10:5173
  VITE_HMR_HOST=192.168.1.10
  ```
- `APP_ENV=local` allows camera checks to private IPs. From inside containers, a MediaMTX
  relay on the Docker host is reachable at `host.docker.internal` (mapped via `host-gateway`).
- Container logs use Docker's `json-file` driver with rotation (`10m` × `5` per container).

Useful commands:

```bash
docker compose logs -f app queue scheduler vite
docker compose exec app php artisan test
docker compose exec app php artisan migrate --force
docker compose exec queue php artisan queue:failed
docker compose down            # stop (keeps DB volume)
docker compose down -v         # stop and wipe dev DB
```

## Git Flow & Releases

Production is tracked by `main` and version tags. Pushing to `main` does **not** deploy;
production deployment runs only from a `v*` tag (or a manual `workflow_dispatch` of the
deploy workflow with production environment approval).

| Branch | Purpose |
| ------ | ------- |
| `main` | Production-ready history. Only merged from `release/*` or `hotfix/*`; every release is tagged (`vMAJOR.MINOR.PATCH`). |
| `develop` | Integration branch for the next release. Feature and fix PRs target `develop`. |
| `feat/<name>` | New feature branched from `develop`. |
| `fix/<name>` | Non-urgent bug fix branched from `develop`. |
| `release/vX.Y.Z` | Release candidate created from `develop`; only release fixes/version bumps. Tested by CI, merged to `main`, then back-merged to `develop`. |
| `hotfix/vX.Y.Z` | Emergency fix branched from `main`; merged to `main`, tagged, deployed, then back-merged to `develop`. |

### Feature workflow

```bash
git switch develop
git pull --ff-only origin develop
git switch -c feat/my-feature
# ...edit, commit...
git push -u origin feat/my-feature
# Open a pull request targeting develop; CI must pass before merge.
```

### Release workflow

```bash
git switch develop
git pull --ff-only origin develop
git switch -c release/v1.0.0
git push -u origin release/v1.0.0

# Verify CI (Pint, PHPUnit, Vite build, Compose config, Docker production/nginx builds).
# Open a PR: release/v1.0.0 -> main and merge when green.

git switch main
git pull --ff-only origin main
git tag -a v1.0.0 -m "Release v1.0.0"
git push origin v1.0.0          # triggers Deploy to Production

# Back-merge the release commit into develop so they stay aligned.
git switch develop
git pull --ff-only origin develop
git merge --no-ff main
git push origin develop
```

### Hotfix workflow

```bash
git switch main
git pull --ff-only origin main
git switch -c hotfix/v1.0.1
# ...fix and commit...
# PR -> main, merge, then tag and push:
git switch main && git pull --ff-only origin main
git tag -a v1.0.1 -m "Hotfix v1.0.1"
git push origin v1.0.1
git switch develop && git merge --no-ff main && git push origin develop
```

Recommended GitHub branch protection:

- `main` and `develop`: require pull requests, require CI status checks, dismiss stale approvals,
  block force-pushes and deletions, auto-delete merged branches.
- Create a GitHub Environment named `production` with required reviewers so the deploy job waits
  for manual approval. Store `DEPLOY_*` secrets in that environment.

### Database migration safety

The camera stream-provider refactor (`2026_12_19_000000_refactor_cameras_to_stream_id_and_provider.php`)
is a **destructive** migration: it removes legacy columns after migrating data. Before releasing
such a migration:

1. Dump production (or a current copy) and restore it to a staging/local PostgreSQL instance.
2. Run the new release's `init`/`php artisan migrate --force` against that copy.
3. The migration runs a preflight check first. If any legacy `stream_url` is unrecognized or two
   cameras resolve to the same `(provider, stream_id)`, it aborts **before changing the schema**
   and prints the offending camera IDs. Fix or remove those rows, then retry.
4. Verify camera counts, categories, `/up`, `/cameras.json`, `/`, admin login, and stream playback.
5. Take a fresh pre-deploy backup (automatic) and know the restore steps below before cutover.

## Production (Docker on VPS)

### Services

| Service     | Purpose |
| ----------- | ------- |
| `init`      | One-shot release job: `config:clear`, package discovery, `migrate --force`, `optimize:clear`, `optimize`, fix volume permissions |
| `app`       | PHP-FPM on port 9000 (not published); production OPcache with `validate_timestamps=0` |
| `queue`     | `php artisan queue:work --sleep=3 --tries=3 --max-time=3600` |
| `scheduler` | `php artisan schedule:work` (needed for 20-second camera status checks) |
| `nginx`     | Serves static assets + `/storage`, proxies PHP to `app:9000`; publishes HTTP/HTTPS ports |
| `db`        | PostgreSQL 15 with named volume `pgdata`; no host port published |

Named volumes: `pgdata` (database), `storage` (Laravel storage/shared with nginx),
`bootstrap_cache` (config/route/view caches built by `init` and read by app/queue/scheduler).
App/queue/scheduler/init/nginx use `no-new-privileges`; containers use rotated json-file logs.

### One-time server preparation

1. **Install Docker Engine + Compose v2** on the VPS and ensure the deploy user can run
   Docker (`sudo usermod -aG docker <deploy-user>`, then log out/in).

2. **Get the repository on the server** (the deploy workflow fetches and resets this checkout
   to the released tag commit):

   ```bash
   sudo mkdir -p /var/www/monitoring-cctv
   sudo chown "$USER:$USER" /var/www/monitoring-cctv
   git clone https://github.com/pramudiairgi/monitoring-cctv.git /var/www/monitoring-cctv
   ```

3. **Allow the server to pull GHCR images.** Packages are private by default. Either make
   both packages public in GitHub → Packages, or create a GitHub PAT with `read:packages`
   and log in as the deploy user:

   ```bash
   docker login ghcr.io -u <github-username>
   ```

4. **Stop the old native stack before cutover** so ports 80/443 are free and nothing writes to
   the old database. Back up the old database first:

   ```bash
   pg_dump -p 5431 -U postgres cctv_monitoring | gzip > ~/backup-cctv-$(date +%F).sql.gz
   sudo systemctl disable --now nginx php8.4-fpm supervisor
   ```

   If a host nginx must stay in front (e.g. shared VPS), set `HTTP_PORT=127.0.0.1:8080`
   in `.env` and point the host reverse proxy at `127.0.0.1:8080`. In that mode keep
   `NGINX_TEMPLATE=http.conf.template`, set `APP_URL=https://...` and
   `SESSION_SECURE_COOKIE=true`, and set `TRUSTED_PROXIES` to the host proxy address/CIDR
   **only** if that proxy overwrites `X-Forwarded-*` headers. Leave `TRUSTED_PROXIES` empty
   when container Nginx is the public edge.

5. **Create `.env`.** The first `deploy/deploy.sh` run creates it automatically from
   `deploy/.env.production.example` with a generated `APP_KEY` and `DB_PASSWORD`. You can
   also create it manually:

   ```bash
   cp deploy/.env.production.example .env
   chmod 600 .env
   # Generate values:
   #   APP_KEY=base64:$(openssl rand -base64 32)
   #   DB_PASSWORD=<strong password>
   # Edit APP_URL, SERVER_NAME, HTTP_PORT, MAIL_*, STREAM_URL_ALLOWED_HOSTS as needed.
   ```

   Production values differ from native: `DB_HOST=db`, `DB_PORT=5432`, `LOG_CHANNEL=stderr`.
   For a fresh HTTP bootstrap keep `APP_URL=http://...`, `SESSION_SECURE_COOKIE=false`,
   `NGINX_TEMPLATE=http.conf.template` until certificates exist (see HTTPS below).

6. **Open firewall ports 80 and 443** if the VPS firewall is enabled.

7. **Deploy once and seed a fresh install:** after the first image build succeeds, either
   deploy a release tag via GitHub Actions or manually on the server:

   ```bash
   bash deploy/deploy.sh latest
   docker compose -f compose.prod.yaml exec app php artisan db:seed --force
   ```

   Seeding is a **one-time fresh-install step**; deploys never run seeders. Change the
   default admin password immediately (`admin@monitoring.com` / `katasandi`).

### CI/CD (GitHub Actions)

- `.github/workflows/ci.yml` runs on pull requests to `main`/`develop` and pushes to
  `develop`/`release/**`:
  1. `lint` — Pint.
  2. `test` — Vite production build + PHPUnit (coverage).
  3. `docker-config` — validates `compose.yaml`, `compose.prod.yaml`, and the HTTPS override.
  4. `docker-build` — builds the `production` and `nginx` Dockerfile targets **without pushing**
     so PRs catch image build failures before merge.
- `.github/workflows/deploy.yml` runs on pushed `v*` tags or manual `workflow_dispatch`
  (requires approval if the `production` environment has reviewers):
  1. `test` — Pint + PHPUnit.
  2. `build-and-push` — builds and pushes both images to GHCR tagged with the full commit SHA,
     the release tag/version, and `latest` for release tags.
  3. `deploy` — SSHes to the server, fetches origin, resets the checkout to the released SHA,
     and runs `IMAGE_TAG=<sha> bash deploy/deploy.sh`.

Required GitHub secrets in the `production` environment:

| Secret           | Description                                      |
| ---------------- | ------------------------------------------------ |
| `DEPLOY_HOST`    | VPS hostname/IP                                  |
| `DEPLOY_USER`    | SSH user (must be in the `docker` group)         |
| `DEPLOY_SSH_KEY` | Private SSH key for that user                    |
| `DEPLOY_PORT`    | Optional SSH port (default `22`)                 |
| `DEPLOY_APP_DIR` | Optional app directory (default `/var/www/monitoring-cctv`) |

`APP_KEY`, `DB_PASSWORD`, and other runtime secrets live only in the server's `.env`;
they are not stored in GitHub.

### What `deploy/deploy.sh` does

1. Validates `.env` (creates it on first run with generated secrets; asserts production
   settings, `APP_DEBUG=false`, and HTTPS/APP_URL/cookie consistency in HTTPS mode).
2. Automatically adds `-f compose.prod.https.yaml` when `NGINX_TEMPLATE=https.conf.template`;
   pulls the requested image tag.
3. In HTTPS mode, verifies the certificate files for `SERVER_NAME` exist in the mounted
   `CERTBOT_DIR` before replacing containers.
4. If `db` is already running, backups PostgreSQL **and** the storage volume through
   `deploy/backup.sh`; deployment aborts if the backup fails. Old local backups are pruned
   by `BACKUP_RETENTION_DAYS` (default 14 days).
5. Runs `docker compose up -d --remove-orphans`; `init` clears stale config, migrates, clears
   runtime caches, warms production caches, then `app`, `queue`, `scheduler`, and `nginx` start.
6. Waits for health: HTTP mode checks `http://127.0.0.1:<port>/up`; HTTPS mode checks
   `https://<domain>/up` with certificate verification via `--resolve` **and** verifies HTTP
   port 80 returns a redirect to HTTPS.

Manual deploy / code-only rollback on the server:

```bash
# Deploy a specific image tag/commit SHA already pushed to GHCR
bash deploy/deploy.sh <tag-or-commit-sha>

# Code-only rollback (safe only if the newer release has no destructive schema change)
bash deploy/deploy.sh <previous-tag>

# Preview the exact compose command for the current .env:
docker compose -f compose.prod.yaml -f compose.prod.https.yaml config -q
```

If the bad release included a destructive migration, restore the database/storage backups
as described below before starting the previous release; swapping images alone is not enough.

### Backups

`deploy/backup.sh` creates timestamped backups in `BACKUP_DIR` (default `backups/`):

- `cctv-YYYYMMDD-HHMMSS.sql.gz` — `pg_dump` via the compose `db` service.
- `storage-YYYYMMDD-HHMMSS.tar.gz` — Laravel storage volume contents (excluding reproducible
  framework cache/views and logs).

It serializes concurrent runs with `flock` when available, keeps local backups for
`BACKUP_RETENTION_DAYS` (default 14; `0` keeps everything), and supports an optional offsite
hook:

```bash
# Example hook script (chmod +x), rclone configured with an S3-compatible remote:
#!/bin/bash
set -euo pipefail
BACKUP_DIR="$1"; STAMP="$2"; DB_FILE="$3"; STORAGE_FILE="$4"
rclone copy "$DB_FILE" "s3:cctv-backups/$STAMP/"
[ -z "$STORAGE_FILE" ] || rclone copy "$STORAGE_FILE" "s3:cctv-backups/$STAMP/"
```

Set `BACKUP_OFFSITE_HOOK=/usr/local/bin/cctv-offsite-backup` in the cron environment (or export
it before calling `deploy/backup.sh`). `deploy/deploy.sh` also reads `BACKUP_DIR`,
`BACKUP_RETENTION_DAYS`, and `BACKUP_OFFSITE_HOOK` from `.env`, with shell environment variables
taking precedence. A non-zero hook exit marks the backup run as failed while leaving local
files in place.

Install the nightly cron (adjust path/retention):

```bash
sudo cp deploy/backup-cron.example /etc/cron.d/cctv-backup
sudo chmod 644 /etc/cron.d/cctv-backup
```

Pre-deploy backups run automatically on every deploy. Refresh runtime secrets/config still live
only in `.env`; keep a secure copy outside the repo.

**Restore (tested sequence):**

```bash
cd /var/www/monitoring-cctv

# 1. Stop application writers (keep db running for the SQL restore)
docker compose -f compose.prod.yaml -f compose.prod.https.yaml stop app queue scheduler nginx

# 2. Restore PostgreSQL
gunzip -c backups/cctv-YYYYMMDD-HHMMSS.sql.gz | \
  docker compose -f compose.prod.yaml -f compose.prod.https.yaml exec -T db \
  sh -c 'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" "$POSTGRES_DB"'

# 3. Restore storage volume (app service is used one-shot; no dependencies started)
docker compose -f compose.prod.yaml -f compose.prod.https.yaml run --rm --no-deps -T app \
  sh -c 'find /var/www/html/storage -mindepth 1 -maxdepth 1 -exec rm -rf {} + && tar -xzf - -C /var/www/html/storage' \
  < backups/storage-YYYYMMDD-HHMMSS.tar.gz

# 4. Start the stack again
docker compose -f compose.prod.yaml -f compose.prod.https.yaml up -d
```

For a destructive migration rollback, restore the backups taken before that deploy and then
start the previous image tag (see code-only rollback above). If HTTPS is not enabled, omit
`-f compose.prod.https.yaml` from the commands.

### HTTPS (Let's Encrypt / Certbot)

HTTP mode on port 80 is only for bootstrap/ACME. Issue a certificate using Certbot's webroot
mode; the Nginx container serves `/.well-known/acme-challenge/` from `docker/certbot/www`:

```bash
sudo apt-get install -y certbot
sudo certbot certonly --webroot \
  -w /var/www/monitoring-cctv/docker/certbot/www \
  -d live.polisihebat.org \
  --agree-tos -m admin@live.polisihebat.org
```

Then update `.env`:

```env
APP_URL=https://live.polisihebat.org
SESSION_SECURE_COOKIE=true
NGINX_TEMPLATE=https.conf.template
HTTP_PORT=80
HTTPS_PORT=443
CERTBOT_DIR=/etc/letsencrypt
```

Redeploy normally; `deploy.sh` now includes `compose.prod.https.yaml` automatically,
checks the certificate mount, waits for HTTPS `/up`, and verifies HTTP port 80 redirects to
HTTPS. Do **not** bypass the script with `docker compose -f compose.prod.yaml up -d` while
HTTPS is enabled, or port 443 and the certificate mount will be missing.

Renewal is handled by Certbot's systemd timer; install the deploy hook so Nginx reloads
after a successful renewal:

```bash
sudo cp deploy/certbot-reload-nginx.sh.example /etc/letsencrypt/renewal-hooks/deploy/reload-monitoring-cctv.sh
sudo chmod 755 /etc/letsencrypt/renewal-hooks/deploy/reload-monitoring-cctv.sh
sudo certbot renew --dry-run
```

Verify:

```bash
curl -I http://live.polisihebat.org/up          # expect 301 -> https://...
curl -fsS https://live.polisihebat.org/up       # expect {"status":"ok","database":"connected"}
curl -sI https://live.polisihebat.org/ | grep -iE 'strict-transport-security|x-content-type-options|referrer-policy'
```

When HTTPS is enabled, session cookies include `Secure`, HSTS is sent with `includeSubDomains`,
and Nginx redirects all HTTP requests except ACME challenges to HTTPS. Static asset locations
also include the security headers (Nginx does not inherit `add_header` into locations that
declare their own headers).

### Optional HLS reverse proxy

The app can rewrite one HLS origin through Nginx to benefit from HTTP/2 multiplexing. It is
off by default. Set both values in `.env` (the Nginx container receives the same variables):

```env
HLS_PROXY_PREFIX=/hls
HLS_PROXY_UPSTREAM=https://livepantau.semarangkota.go.id
```

The prefix must start with `/`; the upstream must be an `http(s)` origin without a path
(trailing slashes on either value are stripped). The Nginx image renders the proxy location at
container start from these variables; if only one is set or a value is invalid, the Nginx
container refuses to start (and deploy health checks fail fast). URLs from other providers stay
direct. The proxy location is only rendered in the active HTTP or HTTPS server, never on the
port-80 redirect server. Rate-limit/bandwidth on the VPS should account for proxied video
traffic if enabled.

## Environment Variables (Production)

| Variable | Notes |
| -------- | ----- |
| `APP_ENV=production`, `APP_DEBUG=false` | Required; deploy script aborts otherwise |
| `APP_KEY` | Generated on first deploy if empty |
| `APP_URL` | `http://...` for HTTP bootstrap, `https://...` for HTTPS; required consistent in HTTPS mode |
| `IMAGE_TAG` | Set by deploy script/CI; used by compose image tags |
| `HTTP_PORT` | Host port mapping, default `80`, or `127.0.0.1:8080` behind host nginx |
| `HTTPS_PORT` | Host 443 mapping used by `compose.prod.https.yaml` (default `443`) |
| `CERTBOT_DIR` | Host Let's Encrypt directory mounted read-only (default `/etc/letsencrypt`) |
| `SERVER_NAME` | Domain used by nginx config template and health checks |
| `NGINX_TEMPLATE` | `http.conf.template` (bootstrap/behind proxy) or `https.conf.template` |
| `TRUSTED_PROXIES` | Empty behind container Nginx; comma-separated proxy IPs/CIDRs only behind a host proxy |
| `DB_HOST=db`, `DB_PORT=5432` | Compose internal service, not `127.0.0.1:5431` |
| `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | Shared by `db` and app containers |
| `CACHE_STORE=database`, `SESSION_DRIVER=database`, `QUEUE_CONNECTION=database` | No Redis |
| `LOG_CHANNEL=stderr` | Container logs via `docker compose logs` (rotated by Compose) |
| `SESSION_SECURE_COOKIE` | `false` for HTTP bootstrap, `true` after HTTPS (required in HTTPS mode) |
| `MAIL_MAILER=log` | Default avoids missing SMTP relay; configure real SMTP when needed |
| `HLS_PROXY_PREFIX`, `HLS_PROXY_UPSTREAM` | Optional, set both together |
| `STREAM_URL_ALLOWED_HOSTS` | Allow private/internal camera relay hosts in production (e.g. `host.docker.internal`) |
| `BACKUP_RETENTION_DAYS` | Backup retention in days (default 14; `0` disables pruning) |
| `BACKUP_OFFSITE_HOOK` | Optional executable for offsite upload after local backup |

## Monitoring & Troubleshooting

```bash
# Add "-f compose.prod.https.yaml" to every production compose command while HTTPS is enabled.
docker compose -f compose.prod.yaml -f compose.prod.https.yaml ps
docker compose -f compose.prod.yaml -f compose.prod.https.yaml logs -f app nginx queue scheduler
docker compose -f compose.prod.yaml -f compose.prod.https.yaml logs init  # migration/cache warmup
docker compose -f compose.prod.yaml -f compose.prod.https.yaml exec app php artisan queue:failed
docker compose -f compose.prod.yaml -f compose.prod.https.yaml exec app php artisan schedule:list
curl -i http://127.0.0.1/up
curl -i https://live.polisihebat.org/up
```

Common issues:

- **Migration aborted with "Cannot migrate cameras table":** clean the listed cameras (delete
  or fix malformed URLs / duplicate provider+stream rows) in the old schema, then redeploy. No
  schema changes were applied by the failed migration.
- **502 Bad Gateway:** `app` container unhealthy or not started; check `init` logs (migration
  failure blocks dependent services) and `app` health.
- **HTTPS deploy fails with missing certificate:** verify `/etc/letsencrypt/live/<SERVER_NAME>/`
  exists on the host (or `CERTBOT_DIR` path) and that the certificate includes the domain.
- **HTTPS deploy says APP_URL/SESSION_SECURE_COOKIE inconsistent:** update `.env` to https and
  set `SESSION_SECURE_COOKIE=true`.
- **GHCR pull denied:** package is private and server not logged in; run `docker login ghcr.io`.
- **Port 80/443 already in use:** old native nginx still running, or another service holds the
  port; stop it or set `HTTP_PORT=127.0.0.1:8080` and use a host reverse proxy.
- **Permission denied on `storage`/`bootstrap/cache`:** `init` should chown named volumes;
  re-run `docker compose -f compose.prod.yaml up -d init` (or `down` the app/queue containers
  first) and inspect logs.
- **Camera probes blocked:** in production private IPs are blocked by SSRF guard; add the
  internal relay hostname to `STREAM_URL_ALLOWED_HOSTS`.
- **Spoofed client IP / throttling issues:** leave `TRUSTED_PROXIES` empty when container Nginx
  is directly exposed. Only configure trusted proxy IPs when a trusted host proxy overwrites
  forwarded headers.
