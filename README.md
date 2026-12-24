# CCTV Monitoring

Real-time CCTV monitoring dashboard with HLS stream playback, camera health checks, and telemetry collection.

## Tech Stack

- **Backend:** Laravel 13 + PHP 8.4
- **Database:** PostgreSQL 15 (Docker)
- **Frontend:** Blade + Tailwind CSS 4 + Vite 8 + hls.js
- **Queue:** Database driver
- **Admin:** Filament 5 (SPA mode, dark theme)

## Requirements

- Docker Engine + Docker Compose v2 (recommended for development and production)
- Or for native development only: PHP 8.4+, PostgreSQL 15+, Node.js 22+, Composer

## Quick Start (Docker development — recommended)

```bash
# Clone & configure
git clone <repo-url>
cd monitoring-cctv
cp .env.example .env

# Generate APP_KEY into .env
docker compose -f compose.dev.yaml build
docker compose -f compose.dev.yaml run --rm --no-deps app php artisan key:generate

# Start app, init (migrations), queue, scheduler, vite, postgres, mailpit
docker compose -f compose.dev.yaml up -d

# Optional: dev sample data (admin@monitoring.com / katasandi)
docker compose -f compose.dev.yaml exec app php artisan db:seed --force
```

- Monitoring dashboard: http://localhost:8000
- Vite HMR: http://localhost:5173
- Mailpit: http://localhost:8025
- PostgreSQL from host: `127.0.0.1:5431` (containers use `db:5432`)

If your host UID/GID is not `1000`, set `DOCKER_UID`/`DOCKER_GID` in `.env`.
For LAN access/HMR from another device, set `APP_URL`, `VITE_ORIGIN`, and `VITE_HMR_HOST`
to your host IP in `.env`. See [DEPLOYMENT.md](DEPLOYMENT.md) for details, Git Flow, and production setup.

## Native Development (optional)

```bash
composer setup          # install + migrate + npm build
npm run dev:full        # server + queue + logs + vite
```

### npm Scripts

| Script               | Description                                    |
| -------------------- | ---------------------------------------------- |
| `npm run dev:full`   | Start all services (server, queue, logs, vite) |
| `npm run dev`        | Vite only                                      |
| `npm run dev:server` | PHP artisan serve                              |
| `npm run dev:queue`  | Queue worker                                   |
| `npm run dev:logs`   | Log viewer (pail)                              |
| `npm run build`      | Production build                               |

## Environment

Copy `.env.example` to `.env`. Docker Compose overrides database connection values to
`db:5432` inside containers; host tools can reach the dev PostgreSQL at `127.0.0.1:5431`.
Native development uses `DB_HOST=127.0.0.1` and your local PostgreSQL port.

```env
APP_URL=http://localhost:8000
DB_CONNECTION=pgsql
DB_HOST=db
DB_PORT=5432
DB_DATABASE=cctv_monitoring
DB_USERNAME=postgres
DB_PASSWORD=<secret>

QUEUE_CONNECTION=database
CACHE_STORE=database
SESSION_DRIVER=database
STREAM_CHECK_INTERVAL_SECONDS=20
```

Stream provider templates (`pcctabessmg`, `pantausemar`, `mediamtx`) are
seeded into the database by migration and managed in the admin panel under
**Providers**. `PCCTABESSMG_URL_TEMPLATE`, `PANTAUSEMAR_URL_TEMPLATE`, and
`MEDIAMTX_URL_TEMPLATE` are legacy seed-only values; changing them after the
migration no longer affects runtime URLs.

Production source of truth is `.env.production.example`
(`DB_HOST=db`, `DB_PORT=5432`, `DB_DATABASE=cctv_monitoring`). Production runs
`compose.yaml` in HTTPS-only mode; local Docker development runs `compose.dev.yaml`
over HTTP. Docker deployments do not use Redis; cache, sessions, and queues use the
database.

> Never commit real credentials. Use placeholders locally and a secret
> manager (e.g. HashiCorp Vault, AWS Secrets Manager, Docker secrets, or
> your platform's env/secret store) for production values.

## Features

### Monitoring dashboard (`/`)

- **Auto-play limit** per device type (desktop / mobile landscape / portrait),
  configured in admin under Playback Settings. `0` = unlimited.
- **Priority category** (default `patroli`) plays first when capped; startup is
  staggered with a fixed 350ms delay to avoid thundering-herd on the camera
  server. The delay is not configurable in the admin panel.
- **Manual play**: click ▶ on a standby cell to play inline beyond the cap
  (session-only, exempt from auto-trim); ⏹ stops it. Click a cell for
  fullscreen; `f` toggles grid fullscreen; arrows navigate; `Esc` exits.
- **Cell states**: playing video, `Memuat tayangan...` (loading),
  `Online — klik untuk putar` (standby), offline overlay. Live counter
  (`Live N/M`) in the navbar.
- Camera streams are HLS served directly by the camera server; an optional Nginx `/hls/`
  reverse proxy can be enabled via `HLS_PROXY_PREFIX` + `HLS_PROXY_UPSTREAM`.

### Admin panel (`/admin`)

- Roles: `admin` (full) and `operator` (manage cameras/categories/settings;
  provider management is admin-only, operators can view the provider list).
  Playback Settings page controls auto-play limits and priority category.
- **Providers** page (admin): create/edit URL templates using exactly one
  `{stream_id}` placeholder, and activate/deactivate providers. Deactivating a
  provider blocks resolution for all of its cameras, marks them offline, and
  removes them from the public dashboard. Providers still used by cameras
  cannot be deleted. Slugs are immutable after creation.
- Category slugs auto-generate from names and are normalized on save; slugs
  drive app logic (`patroli` = priority/adaptive/toast) — do not rename
  lightly. Sidebar collapsible on desktop, full-width content.

### Camera catalogue & categories

- `Live Patroli` (`patroli`) + `Monitoring – Lalin/Polsek/Kantor` sub-groups.
- `CameraSeeder` is **non-destructive by default**: it creates missing cameras
  keyed by `(provider_id, stream_id)` (matched to provider slugs from the
  initial provider definitions) and refreshes their category, but never
  overwrites `name`, `is_live`, `is_enabled`, or `order` on existing rows.
- Full stream URLs are not stored in the database; `StreamUrlResolver` resolves
  `.m3u8` URLs from active provider templates in the `stream_providers` table.
  Inactive providers do not resolve, so their cameras drop out of the public
  export immediately.
- Public views and `/cameras.json` only export streams where `is_live = true`
  AND `is_enabled = true`.
- Seeders are **not run by deploys** — production cameras are managed from the
  admin panel. Pruning cameras missing from the catalogue (and deleting retired
  category slugs) is **opt-in** via `CAMERA_SEEDER_PRUNE=true` when running
  `db:seed` manually.

## Artisan Commands

| Command                             | Description                                                               | Schedule            |
| ----------------------------------- | ------------------------------------------------------------------------- | ------------------- |
| `cameras:check-status`              | Concurrently probe resolved stream URLs (`HEAD`/`GET`), update `is_live` | Every 20s (default) |
| `cameras:check-status --only=14,16` | Check specific cameras only                                               | Manual              |
| `cameras:export`                    | Export live & enabled cameras to JSON (called by check-status)            | On demand           |
| `telemetry:prune --hours=6`         | Delete telemetry older than N hours                                       | Every hour          |

## Schedule

Defined in `routes/console.php` (controlled by `STREAM_CHECK_INTERVAL_SECONDS`, default `20`):

```php
Schedule::command('cameras:check-status')->withoutOverlapping()->everyTwentySeconds();
Schedule::command('telemetry:prune --hours=6')->hourly()->withoutOverlapping();
```

## API Endpoints

| Method | Endpoint         | Description              |
| ------ | ---------------- | ------------------------ |
| GET    | `/`              | Monitoring dashboard     |
| GET    | `/cameras.json`  | Camera list (cached 60s) |
| POST   | `/api/telemetry` | Submit telemetry data    |
| GET    | `/up`            | Health check             |

## Database Schema

### Tables

| Table                 | Description                                         |
| --------------------- | --------------------------------------------------- |
| `cameras`             | CCTV camera references (`provider_id`, `stream_id`) |
| `stream_providers`    | Provider URL templates and active state (admin-managed) |
| `categories`          | Camera categories (flat; `patroli` drives priority) |
| `settings`            | Key-value app settings (playback, etc.)             |
| `users`               | Admin/operator accounts (`role`: admin/operator)    |
| `patrol_logs`         | Patrol activity log                                 |
| `stream_telemetry`    | Stream health telemetry (6h retention)              |
| `personal_access_tokens` | API tokens                                       |
| `permission_tables`   | Spatie permission tables (Shield)                   |
| `jobs`                | Queue jobs                                          |
| `failed_jobs`         | Failed queue jobs                                   |

## Production Deployment

Production runs on Docker Compose (`compose.yaml`, HTTPS-only) with images built by GitHub
Actions and pushed to GHCR:

- `ghcr.io/pramudiairgi/monitoring-cctv` — PHP-FPM app, `init` release job, queue, scheduler
- `ghcr.io/pramudiairgi/monitoring-cctv-nginx` — nginx static assets + TLS termination

Common services: `init` (cache clear, migrations, cache warmup), `app`, `queue`, `scheduler`,
`nginx`, `db` (PostgreSQL, internal only). No Redis is required. Nginx listens on port 443
for HTTPS and port 80 for HTTP→HTTPS redirects plus ACME certificate challenges. A valid
certificate for `SERVER_NAME` must exist under `CERTBOT_DIR` before the stack starts; there
is no HTTP-only production mode. GitHub Actions never connects to the server: the admin
server updates the checkout, sets `IMAGE_TAG` in `.env`, then runs `docker compose pull` and
`docker compose up -d`.

Releases are Git Flow based:

- `main` is production history; `develop` is integration; work happens on `feat/*`/`fix/*`
  and `release/vX.Y.Z` branches.
- Pull requests to `main`/`develop` run `.github/workflows/ci.yml` (Pint, PHPUnit, Vite build,
  Compose validation, and non-pushing Docker builds of production + nginx images).
- `.github/workflows/deploy.yml` runs on pushed `v*` tags or manual `workflow_dispatch` from
  `main` or a `v*` tag. It runs Pint/PHPUnit and builds/pushes both images to GHCR; it does
  not touch the server. Pushing to `main` does **not** build images or deploy.

No GitHub deploy secrets or `production` environment are required. `APP_KEY`,
`DB_PASSWORD`, and other runtime secrets live only in the server's `.env`.

On the server (after copying `.env.production.example` to `.env` and filling secrets):

```bash
docker compose pull
docker compose up -d
docker compose ps
```

First install only (migrations run automatically via `init`; release startups never run
seeders):

```bash
docker compose exec app php artisan db:seed --force
```

Then change the default admin password immediately (`admin@monitoring.com` / `katasandi`).
Production env template: `.env.production.example`. See [DEPLOYMENT.md](DEPLOYMENT.md) for
full server setup, certificates/Certbot, Git Flow commands, GHCR login, manual
backups/restore, upgrades/rollbacks, and troubleshooting.

## Project Structure

```
app/
├── Console/Commands/      # Artisan commands
├── Http/Controllers/      # API & web controllers
├── Jobs/                  # Queue jobs
├── Models/                # Eloquent models
└── Services/              # Business logic (CameraExport)
```

## License

MIT
