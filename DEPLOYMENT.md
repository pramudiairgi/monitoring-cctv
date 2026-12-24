# Deployment Guide

## Overview

- **Development:** `compose.dev.yaml` runs `init` (migrations), `app`, `queue`, `scheduler`,
  `vite`, `db`, and `mailpit` over HTTP.
- **Production:** `compose.yaml` runs `init` (clear/migrate/warm caches), `app` (PHP-FPM),
  `queue`, `scheduler`, `nginx`, and `db`. Images are built by GitHub Actions and published
  to GHCR (`ghcr.io/pramudiairgi/monitoring-cctv` and `...-nginx`), then pulled by the VPS.
- **HTTPS:** production is HTTPS-only. Nginx serves the app on port 443, redirects port 80
  to HTTPS, and serves ACME challenges on port 80. Certificates for `SERVER_NAME` must exist
  under `CERTBOT_DIR` before the stack starts.
- **Redis is not used.** Cache, sessions, and queues all use PostgreSQL (`database` drivers).

## Local Development (Docker)

Requirements: Docker Engine (or Docker Desktop) with the Compose v2 plugin.

```bash
cp .env.example .env
docker compose -f compose.dev.yaml build

# Generate APP_KEY into the host-mounted .env
docker compose -f compose.dev.yaml run --rm --no-deps app php artisan key:generate

# Start everything (the init service applies migrations first)
docker compose -f compose.dev.yaml up -d

# Optional: dev sample data
docker compose -f compose.dev.yaml exec app php artisan db:seed --force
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
docker compose -f compose.dev.yaml logs -f app queue scheduler vite
docker compose -f compose.dev.yaml exec app php artisan test
docker compose -f compose.dev.yaml exec app php artisan migrate --force
docker compose -f compose.dev.yaml exec queue php artisan queue:failed
docker compose -f compose.dev.yaml down            # stop (keeps DB volume)
docker compose -f compose.dev.yaml down -v         # stop and wipe dev DB
```

## Git Flow & Releases

Production is tracked by `main` and version tags. Pushing to `main` does **not** build or
publish images; the `Publish Production Images` workflow runs only from a pushed `v*` tag
or a manual `workflow_dispatch` from `main` or a `v*` tag.

| Branch | Purpose |
| ------ | ------- |
| `main` | Production-ready history. Only merged from `release/*` or `hotfix/*`; every release is tagged (`vMAJOR.MINOR.PATCH`). |
| `develop` | Integration branch for the next release. Feature and fix PRs target `develop`. |
| `feat/<name>` | New feature branched from `develop`. |
| `fix/<name>` | Non-urgent bug fix branched from `develop`. |
| `release/vX.Y.Z` | Release candidate created from `develop`; only release fixes/version bumps. Tested by CI, merged to `main`, then back-merged to `develop`. |
| `hotfix/vX.Y.Z` | Emergency fix branched from `main`; merged to `main`, tagged, published as images, then back-merged to `develop`. |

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
git push origin v1.0.0          # triggers Publish Production Images (GHCR)

# Back-merge the release commit into develop so they stay aligned.
git switch develop
git pull --ff-only origin develop
git merge --no-ff main
git push origin develop
```

After the workflow pushes the images, the admin server pulls and starts the chosen tag
manually (see Production below).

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
- No GitHub `production` environment reviewers or `DEPLOY_*` secrets are needed because
  workflows only build and publish images; deployments are performed manually on the server.

### Database migration safety

The camera stream-provider refactor (`2026_12_19_000000_refactor_cameras_to_stream_id_and_provider.php`)
is a **destructive** migration: it removes legacy columns after migrating data. Before releasing
such a migration on an existing database:

1. Take a backup and restore it to a staging/local PostgreSQL instance.
2. Run the new release's `init`/`php artisan migrate --force` against that copy.
3. The migration runs a preflight check first. If any legacy `stream_url` is unrecognized or two
   cameras resolve to the same `(provider, stream_id)`, it aborts **before changing the schema**
   and prints the offending camera IDs. Fix or remove those rows, then retry.
4. Verify camera counts, categories, `/up`, `/cameras.json`, `/`, admin login, and stream playback.
5. Take a fresh backup and know the restore steps below before cutover.

A fresh v1.0.0 production database starts empty inside Docker and is seeded once, so there are
no legacy rows to migrate.

## Production (Docker on VPS)

### Services

| Service     | Purpose |
| ----------- | ------- |
| `init`      | One-shot release job: `config:clear`, package discovery, `migrate --force`, `optimize:clear`, `optimize`, fix volume permissions |
| `app`       | PHP-FPM on port 9000 (not published); production OPcache with `validate_timestamps=0` |
| `queue`     | `php artisan queue:work --sleep=3 --tries=3 --max-time=3600` |
| `scheduler` | `php artisan schedule:work` (needed for 20-second camera status checks) |
| `nginx`     | Serves static assets + `/storage`, proxies PHP to `app:9000`; HTTPS on 443, HTTP→HTTPS redirect + ACME on 80, mounts `CERTBOT_DIR` |
| `db`        | PostgreSQL 15 with named volume `pgdata`; no host port published |

Named volumes: `pgdata` (database), `storage` (Laravel storage/shared with nginx),
`bootstrap_cache` (config/route/view caches built by `init` and read by app/queue/scheduler).
App/queue/scheduler/init/nginx use `no-new-privileges`; containers use rotated json-file logs.

### One-time server preparation

1. **Install Docker Engine + Compose v2** on the VPS and ensure the deploy/admin user can run
   Docker (`sudo usermod -aG docker <user>`, then log out/in).

2. **Get the repository on the server:**

   ```bash
   sudo mkdir -p /var/www/monitoring-cctv
   sudo chown "$USER:$USER" /var/www/monitoring-cctv
   git clone https://github.com/pramudiairgi/monitoring-cctv.git /var/www/monitoring-cctv
   cd /var/www/monitoring-cctv
   git fetch --tags --prune
   git checkout v1.0.0
   ```

3. **Allow the server to pull GHCR images.** Packages are private by default. Either make
   both packages public in GitHub → Packages, or create a GitHub PAT with `read:packages`
   and log in as the deploy user:

   ```bash
   docker login ghcr.io -u <github-username>
   ```

4. **Stop the old native stack before cutover** so ports 80/443 are free and nothing writes to
   the old database. This release starts from a fresh Docker database; the old database does
   not need to be migrated or imported. If you want a safety copy of the old data before
   abandoning it, dump it first.

   ```bash
   sudo systemctl disable --now nginx php8.4-fpm supervisor
   # Move the old native environment aside so Docker starts from the production template:
   [ ! -f .env ] || mv .env .env.native.bak
   ```

   The old PostgreSQL service can be left stopped/unused; Docker `db` publishes no host port.

5. **Prepare TLS certificates.** Production is HTTPS-only and Nginx will not start without
   `/etc/letsencrypt/live/<SERVER_NAME>/fullchain.pem` and `privkey.pem` under `CERTBOT_DIR`.

   - If valid Let's Encrypt certificates for `live.polisihebat.org` already exist on the server,
     keep `/etc/letsencrypt` in place and reuse them (set `CERTBOT_DIR=/etc/letsencrypt`).
   - If no certificate exists, issue one before the first `docker compose up -d`. Port 80 must
     be free while Certbot runs:

     ```bash
     sudo apt-get install -y certbot
     sudo certbot certonly --standalone \
       -d live.polisihebat.org \
       --agree-tos -m admin@live.polisihebat.org
     ```

   - Renewal: the Nginx container serves `/.well-known/acme-challenge/` from
     `/var/www/monitoring-cctv/docker/certbot/www`. Install a deploy hook so Nginx reloads after
     renewal:

     ```bash
     sudo mkdir -p /etc/letsencrypt/renewal-hooks/deploy
     sudo tee /etc/letsencrypt/renewal-hooks/deploy/reload-monitoring-cctv.sh >/dev/null <<'EOF'
     #!/bin/sh
     set -eu
     cd /var/www/monitoring-cctv
     docker compose exec -T nginx nginx -s reload
     EOF
     sudo chmod 755 /etc/letsencrypt/renewal-hooks/deploy/reload-monitoring-cctv.sh
     ```

     After the stack is running, switch renewal to the container's webroot so renewals use
     port 80 without stopping Nginx (reissues the certificate once and updates Certbot's
     renewal configuration):

     ```bash
     sudo certbot certonly --webroot \
       -w /var/www/monitoring-cctv/docker/certbot/www \
       -d live.polisihebat.org \
       --force-renewal
     sudo certbot renew --dry-run
     ```

     If you prefer to keep standalone renewal instead, add pre/post renewal hooks that run
     `docker compose stop nginx` and `docker compose start nginx` (brief renewal downtime).

6. **Create `.env` from the production template.** Generate `APP_KEY` and `DB_PASSWORD` and
   adjust `SERVER_NAME`, `APP_URL`, `CERTBOT_DIR`, mail, and `STREAM_URL_ALLOWED_HOSTS` as needed:

   ```bash
   cp .env.production.example .env
   chmod 600 .env
   sed -i "s|^APP_KEY=.*|APP_KEY=base64:$(openssl rand -base64 32)|" .env
   sed -i "s|^DB_PASSWORD=.*|DB_PASSWORD=$(openssl rand -hex 24)|" .env
   # Set the image tag you want to run, e.g. v1.0.0 for a tagged release:
   sed -i 's/^IMAGE_TAG=.*/IMAGE_TAG=v1.0.0/' .env
   ```

   Production values differ from native: `DB_HOST=db`, `DB_PORT=5432`, `LOG_CHANNEL=stderr`,
   `APP_URL=https://...`, `SESSION_SECURE_COOKIE=true`. Keep `HTTP_PORT=80` and
   `HTTPS_PORT=443` unless the host maps different ports.

7. **Open firewall ports 80 and 443** if the VPS firewall is enabled.

8. **Start the stack and verify** (after the release workflow has pushed images to GHCR):

   ```bash
   docker compose pull
   docker compose up -d --remove-orphans
   docker compose ps
   docker compose logs init
   ```

   Then seed the fresh database once. Seeding is a **one-time fresh-install step**; release
   startups never run seeders. Change the default admin password immediately
   (`admin@monitoring.com` / `katasandi`):

   ```bash
   docker compose exec app php artisan db:seed --force
   ```

### CI/CD (GitHub Actions)

- `.github/workflows/ci.yml` runs on pull requests to `main`/`develop` and pushes to
  `develop`/`release/**`:
  1. `lint` — Pint.
  2. `test` — Vite production build + PHPUnit (coverage).
  3. `docker-config` — validates `compose.dev.yaml` and production `compose.yaml`, plus shell
     syntax of container entrypoints.
  4. `docker-build` — builds the `production` and `nginx` Dockerfile targets **without pushing**
     so PRs catch image build failures before merge.
- `.github/workflows/deploy.yml` (`Publish Production Images`) runs on pushed `v*` tags or
  manual `workflow_dispatch` from `main` or a `v*` tag:
  1. `test` — Pint + PHPUnit; version tags must point to a commit contained in `main`.
  2. `build-and-push` — builds and pushes both images to GHCR tagged with the full commit SHA,
     the release tag/version, and `latest` for release tags.

The workflow does **not** SSH to the server and needs no `DEPLOY_*` secrets or GitHub
environment. `APP_KEY`, `DB_PASSWORD`, and other runtime secrets live only in the server's
`.env`; they are not stored in GitHub.

### Manual deploy / upgrade / rollback

After the image workflow succeeds, update the server checkout and image tag, then restart.
Take a backup first when upgrading an existing installation.

```bash
cd /var/www/monitoring-cctv

# 1. Update compose/template files to the release tag
git fetch --tags --prune
git checkout v1.0.0

# 2. Select the image tag in .env
sed -i 's/^IMAGE_TAG=.*/IMAGE_TAG=v1.0.0/' .env

# 3. Pull and restart
docker compose pull
docker compose up -d --remove-orphans
docker compose ps
docker compose logs init
```

Code-only rollback (safe only if the newer release has no destructive schema change) uses the
same steps with the previous tag, e.g. `IMAGE_TAG=v0.9.0`; both images must exist in GHCR.
If the bad release included a destructive migration, restore the database/storage backups as
described below before starting the previous release; swapping images alone is not enough.

### Backups

There is no bundled backup script; run these commands on the server (optionally from a cron
job) before upgrades and on a daily schedule. The `backups/` directory is gitignored.

```bash
cd /var/www/monitoring-cctv
mkdir -p backups && chmod 700 backups
STAMP="$(date +%Y%m%d-%H%M%S)"

# PostgreSQL dump (credentials come from .env via the db service)
docker compose exec -T db sh -c 'pg_dump -U "$POSTGRES_USER" "$POSTGRES_DB"' \
  | gzip > "backups/cctv-$STAMP.sql.gz"

# Laravel storage volume (skip reproducible framework caches/views and logs)
docker compose exec -T app tar -C /var/www/html/storage \
  --exclude='./framework/cache/*' \
  --exclude='./framework/views/*' \
  --exclude='./logs/*' \
  --warning=no-file-changed \
  -czf - . > "backups/storage-$STAMP.tar.gz"
```

Retention example (keep 14 days):

```bash
find backups -maxdepth 1 -type f \
  \( -name 'cctv-*.sql.gz' -o -name 'storage-*.tar.gz' \) \
  -mtime +14 -delete
```

Copy backups offsite with your preferred tool (rclone, object storage, rsync). Keep a secure
copy of `.env` outside the repo.

**Restore (tested sequence):**

```bash
cd /var/www/monitoring-cctv

# 1. Stop application writers (keep db running for the SQL restore)
docker compose stop app queue scheduler nginx

# 2. Restore PostgreSQL
gunzip -c backups/cctv-YYYYMMDD-HHMMSS.sql.gz | \
  docker compose exec -T db \
  sh -c 'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" "$POSTGRES_DB"'

# 3. Restore storage volume (app service is used one-shot; no dependencies started)
docker compose run --rm --no-deps -T app \
  sh -c 'find /var/www/html/storage -mindepth 1 -maxdepth 1 -exec rm -rf {} + && tar -xzf - -C /var/www/html/storage' \
  < backups/storage-YYYYMMDD-HHMMSS.tar.gz

# 4. Start the stack again
docker compose up -d
```

### HTTPS (Let's Encrypt / Certbot)

Production `compose.yaml` always runs the HTTPS Nginx template:

- Port 443 serves the app with TLS and HSTS (`includeSubDomains`).
- Port 80 only redirects to HTTPS and serves `/.well-known/acme-challenge/` from
  `docker/certbot/www`; it never serves the app over HTTP.
- Certificates are mounted read-only from `CERTBOT_DIR` (default `/etc/letsencrypt`) into the
  same path in the Nginx container. The certificate path is
  `/etc/letsencrypt/live/<SERVER_NAME>/fullchain.pem` and `privkey.pem`.
- Required `.env` values:
  ```env
  APP_URL=https://live.polisihebat.org
  SERVER_NAME=live.polisihebat.org
  SESSION_SECURE_COOKIE=true
  HTTP_PORT=80
  HTTPS_PORT=443
  CERTBOT_DIR=/etc/letsencrypt
  ```

Because there is no HTTP-only production mode, issue/preserve the certificate before the first
`docker compose up -d` (see One-time server preparation). Renewal uses Certbot's systemd timer;
install the reload hook and switch renewal to the container webroot as shown above.

Verify:

```bash
curl -I http://live.polisihebat.org/up          # expect 301/308 -> https://...
curl -fsS https://live.polisihebat.org/up       # expect {"status":"ok","database":"connected"}
curl -sI https://live.polisihebat.org/ | grep -iE 'strict-transport-security|x-content-type-options|referrer-policy'
docker compose ps                               # nginx should be healthy via HTTPS healthcheck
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
container refuses to start. URLs from other providers stay direct. The proxy location is only
rendered in the HTTPS server, never on the port-80 redirect server. Rate-limit/bandwidth on
the VPS should account for proxied video traffic if enabled.

## Environment Variables (Production)

| Variable | Notes |
| -------- | ----- |
| `APP_ENV=production`, `APP_DEBUG=false` | Required |
| `APP_KEY` | Generate with `base64:$(openssl rand -base64 32)` before first start |
| `APP_URL` | Must be the HTTPS URL for `SERVER_NAME` (e.g. `https://live.polisihebat.org`) |
| `IMAGE_TAG` | Image tag to pull/run (release version such as `v1.0.0`, a commit SHA, or `latest`) |
| `HTTP_PORT` | Host port mapping for redirect/ACME, default `80` |
| `HTTPS_PORT` | Host port mapping for HTTPS, default `443` |
| `CERTBOT_DIR` | Host Let's Encrypt directory mounted read-only (default `/etc/letsencrypt`) |
| `SERVER_NAME` | Domain used by the Nginx HTTPS template, certificate path, and redirects |
| `TRUSTED_PROXIES` | Empty when container Nginx is the public edge; comma-separated proxy IPs/CIDRs only behind a trusted proxy that overwrites `X-Forwarded-*` headers |
| `DB_HOST=db`, `DB_PORT=5432` | Compose internal service, not `127.0.0.1:5431` |
| `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | Shared by `db` and app containers |
| `CACHE_STORE=database`, `SESSION_DRIVER=database`, `QUEUE_CONNECTION=database` | No Redis |
| `LOG_CHANNEL=stderr` | Container logs via `docker compose logs` (rotated by Compose) |
| `SESSION_SECURE_COOKIE=true` | Production is HTTPS-only; keep `true` |
| `MAIL_MAILER=log` | Default avoids missing SMTP relay; configure real SMTP when needed |
| `HLS_PROXY_PREFIX`, `HLS_PROXY_UPSTREAM` | Optional, set both together |
| `STREAM_URL_ALLOWED_HOSTS` | Allow private/internal camera relay hosts in production (e.g. `host.docker.internal`) |

## Monitoring & Troubleshooting

```bash
docker compose ps
docker compose logs -f app nginx queue scheduler
docker compose logs init                       # migration/cache warmup
docker compose exec app php artisan queue:failed
docker compose exec app php artisan schedule:list
curl -i http://127.0.0.1/up                    # expect redirect to https://
curl -fsS https://live.polisihebat.org/up      # expect 200
```

Common issues:

- **Nginx fails to start with missing certificate:** verify
  `/etc/letsencrypt/live/<SERVER_NAME>/fullchain.pem` and `privkey.pem` exist on the host
  (or under `CERTBOT_DIR`) before `docker compose up -d`; issue the certificate with Certbot first.
- **Migration aborted with "Cannot migrate cameras table":** on an existing database, clean
  the listed cameras (delete or fix malformed URLs / duplicate provider+stream rows) in the old
  schema, then redeploy. No schema changes were applied by the failed migration.
- **502 Bad Gateway:** `app` container unhealthy or not started; check `docker compose logs init`
  (migration failure blocks dependent services) and `app` health.
- **GHCR pull denied:** package is private and server not logged in; run `docker login ghcr.io`.
- **Port 80/443 already in use:** old native nginx still running, or another service holds the
  port; stop it or change `HTTP_PORT`/`HTTPS_PORT` in `.env` (port 80 must remain reachable for
  redirects, ACME challenges, and certificate renewal).
- **Permission denied on `storage`/`bootstrap/cache`:** `init` should chown named volumes;
  re-run `docker compose run --rm init` (or stop app/queue containers first) and inspect logs.
- **Camera probes blocked:** in production private IPs are blocked by the SSRF guard; add the
  internal relay hostname to `STREAM_URL_ALLOWED_HOSTS`.
- **Spoofed client IP / throttling issues:** leave `TRUSTED_PROXIES` empty when container Nginx
  is directly exposed. Only configure trusted proxy IPs when a trusted reverse proxy overwrites
  forwarded headers.
