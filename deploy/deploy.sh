#!/bin/bash

# Docker production deploy for the VPS.
# Usage:
#   bash deploy/deploy.sh <image-tag>
#   IMAGE_TAG=<commit-sha> bash deploy/deploy.sh
#
# CI passes the commit SHA; manual runs default to IMAGE_TAG from .env (or latest).
# Images are built and pushed to GHCR by .github/workflows/deploy.yml.

set -euo pipefail

APP_DIR="$(cd "$(dirname "$0")/.." && pwd)"
COMPOSE_FILE="$APP_DIR/compose.prod.yaml"
DOMAIN="${SERVER_NAME:-live.polisihebat.org}"

R='\033[0;31m'; G='\033[0;32m'; Y='\033[1;33m'; B='\033[1;34m'; NC='\033[0m'
info()  { echo -e "${B}[${G}INFO${B}]${NC} $1"; }
ok()    { echo -e "${B}[${G} OK ${B}]${NC} $1"; }
warn()  { echo -e "${B}[${Y}WARN${B}]${NC} $1"; }
fail()  { echo -e "${B}[${R}FAIL${B}]${NC} $1"; exit 1; }
skip()  { echo -e "${B}[${Y}SKIP${B}]${NC} $1"; }

require() {
  command -v "$1" >/dev/null 2>&1 || fail "Required command not found: $1"
}

cd "$APP_DIR" || fail "Cannot cd to $APP_DIR"

# ──────────────────────────── Pre-flight ────────────────────────────
info "Pre-flight checks..."
require docker
require sed
require openssl
command -v curl >/dev/null 2>&1 || warn "curl not found — post-deploy HTTP check will be skipped"
docker compose version >/dev/null 2>&1 || fail "Docker Compose v2 plugin is required (docker compose)"
docker info >/dev/null 2>&1 || fail "Docker daemon is not reachable (is this user in the docker group?)"
[ -f "$COMPOSE_FILE" ] || fail "Missing $COMPOSE_FILE"

echo -e "\n${B}━━━ Monitoring CCTV — Docker Deploy ━━━${NC}\n"

# ──────────────────────────── Environment file ────────────────────────────
info "[1/5] Preparing environment..."

if [ ! -f .env ]; then
  [ -f deploy/.env.production.example ] || fail "deploy/.env.production.example not found"
  cp deploy/.env.production.example .env
  chmod 600 .env

  DB_PASSWORD="$(openssl rand -hex 24)"
  APP_KEY="base64:$(openssl rand -base64 32)"
  sed -i "s|^DB_PASSWORD=.*|DB_PASSWORD=${DB_PASSWORD}|" .env
  sed -i "s|^APP_KEY=.*|APP_KEY=${APP_KEY}|" .env
  ok ".env created with generated APP_KEY and DB_PASSWORD"
else
  skip ".env already exists — keeping existing secrets"
  if grep -q '^APP_KEY=$' .env; then
    APP_KEY="base64:$(openssl rand -base64 32)"
    sed -i "s|^APP_KEY=.*|APP_KEY=${APP_KEY}|" .env
    ok "Generated missing APP_KEY in .env"
  fi
fi

grep -q '^APP_KEY=base64:' .env || fail "APP_KEY is missing/invalid in .env — run: openssl rand -base64 32 and prefix with base64:"
grep -q '^DB_PASSWORD=__SET_BY_DEPLOY_SCRIPT__' .env && fail "DB_PASSWORD still has the template placeholder — set a strong password in .env (or remove .env and rerun to auto-generate one)"
grep -Eq '^DB_PASSWORD=.+' .env || fail "DB_PASSWORD is empty in .env"
grep -q '^APP_DEBUG=false' .env || fail "APP_DEBUG must be false in production .env"
grep -q '^APP_ENV=production' .env || warn "APP_ENV is not production in .env"

ENV_SERVER_NAME="$(grep -E '^SERVER_NAME=' .env | tail -1 | cut -d= -f2- | tr -d '"' || true)"
[ -n "$ENV_SERVER_NAME" ] && DOMAIN="$ENV_SERVER_NAME"

# ──────────────────────────── Image tag ────────────────────────────
ENV_IMAGE_TAG="$(grep -E '^IMAGE_TAG=' .env | tail -1 | cut -d= -f2- | tr -d '"' || true)"
IMAGE_TAG="${1:-${IMAGE_TAG:-${ENV_IMAGE_TAG:-latest}}}"
[[ "$IMAGE_TAG" =~ ^[A-Za-z0-9._-]+$ ]] || fail "Invalid IMAGE_TAG: $IMAGE_TAG"
export IMAGE_TAG

if grep -q '^IMAGE_TAG=' .env; then
  sed -i "s|^IMAGE_TAG=.*|IMAGE_TAG=${IMAGE_TAG}|" .env
else
  printf '\nIMAGE_TAG=%s\n' "$IMAGE_TAG" >> .env
fi

info "Deploying image tag: $IMAGE_TAG"

COMPOSE=(docker compose -f "$COMPOSE_FILE")

# ──────────────────────────── Pull ────────────────────────────
info "[2/5] Pulling images..."
"${COMPOSE[@]}" pull || fail "docker compose pull failed — check GHCR login/package visibility"

# ──────────────────────────── Backup ────────────────────────────
info "[3/5] Backing up database (if running)..."
if "${COMPOSE[@]}" ps --status running --services 2>/dev/null | grep -qx db; then
  mkdir -p "$APP_DIR/backups"
  chmod 700 "$APP_DIR/backups"
  BACKUP_FILE="$APP_DIR/backups/cctv-$(date +%Y%m%d-%H%M%S).sql.gz"
  if "${COMPOSE[@]}" exec -T db sh -c 'pg_dump -U "$POSTGRES_USER" "$POSTGRES_DB"' | gzip > "$BACKUP_FILE"; then
    ok "Database backup saved: $BACKUP_FILE"
  else
    rm -f "$BACKUP_FILE"
    fail "Database backup failed — deploy aborted"
  fi
else
  skip "db container not running yet (fresh install) — skipping pre-deploy backup"
fi

# ──────────────────────────── Up ────────────────────────────
info "[4/5] Starting stack (init runs migrations + warms caches)..."
"${COMPOSE[@]}" up -d --remove-orphans || fail "docker compose up failed — check: docker compose -f compose.prod.yaml logs init app"
ok "Containers started"

# ──────────────────────────── Health check ────────────────────────────
info "[5/5] Health check..."
if command -v curl >/dev/null 2>&1; then
  ENV_HTTP_PORT="$(grep -E '^HTTP_PORT=' .env | tail -1 | cut -d= -f2- | tr -d '"' || true)"
  HTTP_PORT_VALUE="${HTTP_PORT:-${ENV_HTTP_PORT:-80}}"
  HOST_PORT="${HTTP_PORT_VALUE##*:}"
  [ -n "$HOST_PORT" ] || HOST_PORT=80

  HTTP_CODE=""
  for _ in 1 2 3 4 5 6 7 8 9 10 11 12 13 14 15; do
    HTTP_CODE="$(curl -sS -o /dev/null -w '%{http_code}' --max-time 5 "http://127.0.0.1:${HOST_PORT}/up" 2>/dev/null || true)"
    case "$HTTP_CODE" in
      2*|3*) break ;;
    esac
    sleep 2
  done

  case "$HTTP_CODE" in
    2*|3*)
      ok "Health check http://127.0.0.1:${HOST_PORT}/up = $HTTP_CODE"
      ;;
    *)
      fail "Health check failed (HTTP ${HTTP_CODE:-no response}) — inspect: docker compose -f compose.prod.yaml ps && docker compose -f compose.prod.yaml logs --tail=100 init app nginx"
      ;;
  esac
else
  warn "curl unavailable — skipping HTTP health check"
fi

"${COMPOSE[@]}" ps

# ──────────────────────────── Final ────────────────────────────
echo -e "\n${G}━━━ Deployment Complete ━━━${NC}"
echo -e "  ${B}Tag:${NC}   $IMAGE_TAG"
echo -e "  ${B}Site:${NC}  http://$DOMAIN"
echo -e "  ${B}Admin:${NC} http://$DOMAIN/admin"
echo -e ""
echo -e "  ${Y}First install only:${NC}"
echo -e "  - Seed once: docker compose -f compose.prod.yaml exec app php artisan db:seed --force"
echo -e "  - Change the default admin password immediately (admin@monitoring.com / katasandi)."
echo -e ""
echo -e "  ${Y}Operations:${NC}"
echo -e "  - Logs:   docker compose -f compose.prod.yaml logs -f app nginx queue scheduler"
echo -e "  - Status: docker compose -f compose.prod.yaml ps"
echo -e "  - Rollback: bash deploy/deploy.sh <previous-tag>"
echo -e ""
