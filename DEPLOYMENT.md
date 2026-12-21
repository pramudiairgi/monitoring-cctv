# Deployment Guide

## Overview

- **Development:** `compose.yaml` runs `init` (migrations), `app`, `queue`, `scheduler`, `vite`, `db`, and `mailpit`.
- **Production:** `compose.prod.yaml` runs `init` (migrate + warm caches), `app` (PHP-FPM),
  `queue`, `scheduler`, `nginx`, and `db`. Images are built by GitHub Actions and published
  to GHCR (`ghcr.io/pramudiairgi/monitoring-cctv` and `...-nginx`), then pulled by the VPS.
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
- Vite uses `VITE_ORIGIN=http://localhost:5173` and `VITE_HMR_HOST=localhost` by default.
  To use hot reload from another device on your LAN, override both values in `.env`.
- `APP_ENV=local` allows camera checks to private IPs. From inside containers, a MediaMTX
  relay on the Docker host is reachable at `host.docker.internal` (mapped via `host-gateway`).

Useful commands:

```bash
docker compose logs -f app queue scheduler vite
docker compose exec app php artisan test
docker compose exec app php artisan migrate --force
docker compose exec queue php artisan queue:failed
docker compose down            # stop (keeps DB volume)
docker compose down -v         # stop and wipe dev DB
```

## Production (Docker on VPS)

### Services

| Service     | Purpose |
| ----------- | ------- |
| `init`      | One-shot release job: package discovery, `migrate --force`, `optimize`, fix volume permissions |
| `app`       | PHP-FPM on port 9000 (not published) |
| `queue`     | `php artisan queue:work --sleep=3 --tries=3 --max-time=3600` |
| `scheduler` | `php artisan schedule:work` (needed for 20-second camera status checks) |
| `nginx`     | Serves static assets + `/storage`, proxies PHP to `app:9000`; publishes `${HTTP_PORT:-80}` |
| `db`        | PostgreSQL 15 with named volume `pgdata`; no host port published |

Named volumes: `pgdata` (database), `storage` (Laravel storage/shared with nginx),
`bootstrap_cache` (config/route/view caches built by `init` and read by app/queue/scheduler).

### One-time server preparation

1. **Install Docker Engine + Compose v2** on the VPS and ensure the deploy user can run
   Docker (`sudo usermod -aG docker <deploy-user>`, then log out/in).

2. **Get the repository on the server** (the deploy workflow resets it to `origin/main`):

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

4. **Stop the old native stack before cutover** so port 80 is free and nothing writes to
   the old database. Back up the old database first:

   ```bash
   pg_dump -p 5431 -U postgres cctv_monitoring | gzip > ~/backup-cctv-$(date +%F).sql.gz
   sudo systemctl disable --now nginx php8.4-fpm supervisor
   ```

   If a host nginx must stay in front (e.g. shared VPS), set `HTTP_PORT=127.0.0.1:8080`
   in `.env` and point the host reverse proxy at `127.0.0.1:8080`.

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
   Keep `SESSION_SECURE_COOKIE=false` and `APP_URL=http://...` until HTTPS is enabled.

6. **Open firewall port 80** (and 443 later) if the VPS firewall is enabled.

7. **Deploy once and seed a fresh install:** after the first CI build succeeds (see below),
   or manually on the server:

   ```bash
   bash deploy/deploy.sh latest
   docker compose -f compose.prod.yaml exec app php artisan db:seed --force
   ```

   Seeding is a **one-time fresh-install step**; deploys never run seeders. Change the
   default admin password immediately (`admin@monitoring.com` / `katasandi`).

### CI/CD (GitHub Actions)

`.github/workflows/deploy.yml` runs on every push to `main` (or manual dispatch):

1. `test` — Pint + PHPUnit.
2. `build-and-push` — builds the `production` and `nginx` Dockerfile targets and pushes
   to GHCR tagged with the commit SHA and `latest` (uses `GITHUB_TOKEN`, no extra secret).
3. `deploy` — SSHes to the server, resets the checkout to `origin/main`, and runs
   `IMAGE_TAG=<sha> bash deploy/deploy.sh`.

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

1. Validates `.env` (creates it on first run with generated secrets; asserts `APP_DEBUG=false`).
2. Pulls the requested image tag (`docker compose pull`).
3. If `db` is already running, takes a `pg_dump` backup to `backups/cctv-<timestamp>.sql.gz`
   (aborts if backup fails).
4. Runs `docker compose up -d --remove-orphans`; `init` migrates and warms caches before
   `app`, `queue`, `scheduler`, and `nginx` start.
5. Waits for `http://127.0.0.1:<port>/up` and prints container status.

Manual deploy / rollback on the server:

```bash
# Deploy latest from main
git fetch origin main && git reset --hard origin/main
bash deploy/deploy.sh latest

# Roll back to a previous commit SHA (or any tag pushed to GHCR)
bash deploy/deploy.sh <previous-sha>
```

Preview rollback only swaps images; if the bad release included a destructive migration,
restore the database from `backups/` (or your nightly dump) as well.

### Backups

- **Before every deploy:** automatic dump to `backups/cctv-YYYYMMDD-HHMMSS.sql.gz`.
- **Nightly cron:** install `deploy/backup-cron.example` (adjust path/retention):

  ```bash
  sudo cp deploy/backup-cron.example /etc/cron.d/cctv-backup
  ```

- **Restore:**

  ```bash
  gunzip -c /var/backups/cctv/cctv-YYYY-MM-DD.sql.gz | \
    docker compose -f compose.prod.yaml exec -T db psql -U postgres -d cctv_monitoring
  ```

### HTTPS (later)

HTTP on port 80 is the initial production mode. When DNS points at the server and port 80
is reachable, issue a Let's Encrypt certificate using the webroot directory (served by the
nginx container at `/.well-known/acme-challenge/`):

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
```

And start nginx with the HTTPS override (mounts `/etc/letsencrypt` read-only and publishes
port 443):

```bash
docker compose -f compose.prod.yaml -f compose.prod.https.yaml up -d
```

Renewal: add a deploy hook so nginx reloads after `certbot renew`, e.g. in
`/etc/letsencrypt/renewal-hooks/deploy/reload-cctv-nginx.sh`:

```bash
#!/bin/sh
cd /var/www/monitoring-cctv && docker compose -f compose.prod.yaml -f compose.prod.https.yaml exec -T nginx nginx -s reload
```

## Environment Variables (Production)

| Variable | Notes |
| -------- | ----- |
| `APP_ENV=production`, `APP_DEBUG=false` | Required |
| `APP_KEY` | Generated on first deploy if empty |
| `APP_URL` | `http://live.polisihebat.org` initially, then `https://...` |
| `IMAGE_TAG` | Set by deploy script/CI; used by compose image tags |
| `HTTP_PORT` | Host port mapping, default `80`, or `127.0.0.1:8080` behind host nginx |
| `SERVER_NAME` | Domain used by nginx config template |
| `NGINX_TEMPLATE` | `http.conf.template` (default) or `https.conf.template` |
| `DB_HOST=db`, `DB_PORT=5432` | Compose internal service, not `127.0.0.1:5431` |
| `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | Shared by `db` and app containers |
| `CACHE_STORE=database`, `SESSION_DRIVER=database`, `QUEUE_CONNECTION=database` | No Redis |
| `LOG_CHANNEL=stderr` | Container logs via `docker compose logs` |
| `SESSION_SECURE_COOKIE` | `false` for HTTP, `true` after HTTPS |
| `STREAM_URL_ALLOWED_HOSTS` | Allow private/internal camera relay hosts in production (e.g. `host.docker.internal`) |

## Monitoring & Troubleshooting

```bash
docker compose -f compose.prod.yaml ps
docker compose -f compose.prod.yaml logs -f app nginx queue scheduler
docker compose -f compose.prod.yaml logs init        # migration/cache warmup output
docker compose -f compose.prod.yaml exec app php artisan queue:failed
docker compose -f compose.prod.yaml exec app php artisan schedule:list
curl -i http://127.0.0.1/up
```

Common issues:

- **502 Bad Gateway:** `app` container unhealthy or not started; check `init` logs (migration
  failure blocks dependent services) and `app` health.
- **GHCR pull denied:** package is private and server not logged in; run `docker login ghcr.io`.
- **Port 80 already in use:** old native nginx still running, or another service holds port 80;
  stop it or set `HTTP_PORT=127.0.0.1:8080` and use host nginx reverse proxy.
- **Permission denied on `storage`/`bootstrap/cache`:** `init` should chown named volumes;
  re-run `docker compose -f compose.prod.yaml up -d init` (or `down` the app/queue containers
  first) and inspect logs.
- **Camera probes blocked:** in production private IPs are blocked by SSRF guard; add the
  internal relay hostname to `STREAM_URL_ALLOWED_HOSTS`.
