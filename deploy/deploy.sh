#!/bin/bash

# Docker production deploy for the VPS.
# Usage:
#   bash deploy/deploy.sh <image-tag>
#   IMAGE_TAG=<commit-sha> bash deploy/deploy.sh
#
# CI passes the commit SHA; manual runs default to IMAGE_TAG from .env (or latest).
# Images are built and pushed to GHCR by .github/workflows/deploy.yml.
#
# When NGINX_TEMPLATE=https.conf.template in .env, this script automatically
# includes compose.prod.https.yaml (port 443 + /etc/letsencrypt mount) and
# validates HTTPS health/redirect.

set -Eeuo pipefail

APP_DIR="$(cd "$(dirname "$0")/.." && pwd)"
BASE_COMPOSE="$APP_DIR/compose.prod.yaml"
HTTPS_COMPOSE="$APP_DIR/compose.prod.https.yaml"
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

env_get() {
  local key="$1" value
  value="$(grep -E "^${key}=" .env 2>/dev/null | tail -1 | cut -d= -f2- || true)"
  value="${value%\"}"; value="${value#\"}"
  value="${value%\'}"; value="${value#\'}"
  printf '%s' "$value"
}

cd "$APP_DIR" || fail "Cannot cd to $APP_DIR"

# ──────────────────────────── Pre-flight ────────────────────────────
info "Pre-flight checks..."
require docker
require sed
require openssl
require gzip
command -v curl >/dev/null 2>&1 || warn "curl not found — post-deploy HTTP check will be skipped"
docker compose version >/dev/null 2>&1 || fail "Docker Compose v2 plugin is required (docker compose)"
docker info >/dev/null 2>&1 || fail "Docker daemon is not reachable (is this user in the docker group?)"
[ -f "$BASE_COMPOSE" ] || fail "Missing $BASE_COMPOSE"

echo -e "\n${B}━━━ Monitoring CCTV — Docker Deploy ━━━${NC}\n"

# ──────────────────────────── Environment file ────────────────────────────
info "[1/6] Preparing environment..."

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
  if [ -z "$(env_get APP_KEY)" ]; then
    APP_KEY="base64:$(openssl rand -base64 32)"
    sed -i "s|^APP_KEY=.*|APP_KEY=${APP_KEY}|" .env
    ok "Generated missing APP_KEY in .env"
  fi
fi

grep -q '^APP_KEY=base64:' .env || fail "APP_KEY is missing/invalid in .env — run: openssl rand -base64 32 and prefix with base64:"
[ "$(env_get DB_PASSWORD)" != "__SET_BY_DEPLOY_SCRIPT__" ] || fail "DB_PASSWORD still has the template placeholder — set a strong password in .env (or remove .env and rerun to auto-generate one)"
[ -n "$(env_get DB_PASSWORD)" ] || fail "DB_PASSWORD is empty in .env"
[ "$(env_get APP_DEBUG)" = "false" ] || fail "APP_DEBUG must be false in production .env"
[ "$(env_get APP_ENV)" = "production" ] || fail "APP_ENV must be production in .env"

ENV_SERVER_NAME="$(env_get SERVER_NAME)"
[ -n "$ENV_SERVER_NAME" ] && DOMAIN="$ENV_SERVER_NAME"
[[ "$DOMAIN" =~ ^[A-Za-z0-9.-]+$ ]] || fail "Invalid SERVER_NAME: $DOMAIN"
export SERVER_NAME="$DOMAIN"

NGINX_TEMPLATE_VALUE="$(env_get NGINX_TEMPLATE)"
NGINX_TEMPLATE_VALUE="${NGINX_TEMPLATE_VALUE:-http.conf.template}"
case "$NGINX_TEMPLATE_VALUE" in
  http.conf.template|https.conf.template) ;;
  *) fail "NGINX_TEMPLATE must be http.conf.template or https.conf.template" ;;
esac
export NGINX_TEMPLATE="$NGINX_TEMPLATE_VALUE"

APP_URL_VALUE="$(env_get APP_URL)"
case "$APP_URL_VALUE" in
  http://*|https://*) ;;
  *) fail "APP_URL must start with http:// or https:// in .env (got: ${APP_URL_VALUE:-empty})" ;;
esac

USE_HTTPS=false
if [ "$NGINX_TEMPLATE_VALUE" = "https.conf.template" ]; then
  USE_HTTPS=true
  [ -f "$HTTPS_COMPOSE" ] || fail "Missing $HTTPS_COMPOSE"

  case "$APP_URL_VALUE" in
    https://*) ;;
    *) fail "HTTPS mode requires APP_URL=https://... in .env (got: $APP_URL_VALUE)" ;;
  esac
  [ "$(env_get SESSION_SECURE_COOKIE)" = "true" ] || fail "HTTPS mode requires SESSION_SECURE_COOKIE=true in .env"
else
  case "$APP_URL_VALUE" in
    https://*)
      warn "APP_URL is https but NGINX_TEMPLATE is HTTP — only valid when a host reverse proxy terminates TLS"
      if [ "$(env_get SESSION_SECURE_COOKIE)" != "true" ]; then
        warn "APP_URL is https but SESSION_SECURE_COOKIE is not true — set it to true behind a TLS-terminating proxy"
      fi
      ;;
  esac
  if [ "$(env_get SESSION_SECURE_COOKIE)" = "true" ] && [ "${APP_URL_VALUE#http://}" != "$APP_URL_VALUE" ]; then
    warn "SESSION_SECURE_COOKIE=true with an http:// APP_URL — cookies will not be sent over plain HTTP"
  fi
fi

CERTBOT_DIR_VALUE="$(env_get CERTBOT_DIR)"
CERTBOT_DIR_VALUE="${CERTBOT_DIR_VALUE:-/etc/letsencrypt}"
export CERTBOT_DIR="$CERTBOT_DIR_VALUE"

# Backup settings: shell environment wins over values in .env.
ENV_BACKUP_DIR="$(env_get BACKUP_DIR)"
BACKUP_DIR_VALUE="${BACKUP_DIR:-${ENV_BACKUP_DIR:-$APP_DIR/backups}}"
ENV_BACKUP_RETENTION_DAYS="$(env_get BACKUP_RETENTION_DAYS)"
BACKUP_RETENTION_DAYS_VALUE="${BACKUP_RETENTION_DAYS:-${ENV_BACKUP_RETENTION_DAYS:-14}}"
[[ "$BACKUP_RETENTION_DAYS_VALUE" =~ ^[0-9]+$ ]] || fail "BACKUP_RETENTION_DAYS must be a non-negative integer"
ENV_BACKUP_OFFSITE_HOOK="$(env_get BACKUP_OFFSITE_HOOK)"
BACKUP_OFFSITE_HOOK_VALUE="${BACKUP_OFFSITE_HOOK:-${ENV_BACKUP_OFFSITE_HOOK:-}}"

# ──────────────────────────── Image tag ────────────────────────────
ENV_IMAGE_TAG="$(env_get IMAGE_TAG)"
IMAGE_TAG="${1:-${IMAGE_TAG:-${ENV_IMAGE_TAG:-latest}}}"
[[ "$IMAGE_TAG" =~ ^[A-Za-z0-9._-]+$ ]] || fail "Invalid IMAGE_TAG: $IMAGE_TAG"
export IMAGE_TAG

if grep -q '^IMAGE_TAG=' .env; then
  sed -i "s|^IMAGE_TAG=.*|IMAGE_TAG=${IMAGE_TAG}|" .env
else
  printf '\nIMAGE_TAG=%s\n' "$IMAGE_TAG" >> .env
fi

info "Deploying image tag: $IMAGE_TAG"
COMPOSE=(docker compose -f "$BASE_COMPOSE")
if [ "$USE_HTTPS" = true ]; then
  COMPOSE+=(-f "$HTTPS_COMPOSE")
  info "HTTPS mode enabled: NGINX_TEMPLATE=$NGINX_TEMPLATE (compose.prod.https.yaml included)"
fi

# ──────────────────────────── Pull ────────────────────────────
info "[2/6] Pulling images..."
"${COMPOSE[@]}" pull || fail "docker compose pull failed — check GHCR login/package visibility"

if [ "$USE_HTTPS" = true ]; then
  info "Checking TLS certificate mount for $DOMAIN..."
  if ! "${COMPOSE[@]}" run --rm --no-deps --entrypoint sh nginx -c \
    'test -s "/etc/letsencrypt/live/$1/fullchain.pem" && test -s "/etc/letsencrypt/live/$1/privkey.pem"' _ "$DOMAIN"; then
    fail "TLS certificate for $DOMAIN not found under $CERTBOT_DIR — issue it first (see DEPLOYMENT.md)"
  fi
  ok "TLS certificate found for $DOMAIN"
fi

# ──────────────────────────── Backup ────────────────────────────
info "[3/6] Backing up database and storage (if running)..."
if "${COMPOSE[@]}" ps --status running --services 2>/dev/null | grep -qx db; then
  BACKUP_DIR="$BACKUP_DIR_VALUE" \
  BACKUP_RETENTION_DAYS="$BACKUP_RETENTION_DAYS_VALUE" \
  BACKUP_OFFSITE_HOOK="$BACKUP_OFFSITE_HOOK_VALUE" \
  bash "$APP_DIR/deploy/backup.sh" || fail "Pre-deploy backup failed — deploy aborted"
  ok "Pre-deploy backup completed in $BACKUP_DIR_VALUE"
else
  skip "db container not running yet (fresh install) — skipping pre-deploy backup"
fi

# ──────────────────────────── Up ────────────────────────────
info "[4/6] Starting stack (init runs migrations + warms caches)..."
"${COMPOSE[@]}" up -d --remove-orphans || fail "docker compose up failed — check: docker compose -f compose.prod.yaml logs init app"
ok "Containers started"

# ──────────────────────────── Health check ────────────────────────────
info "[5/6] Health check..."
if command -v curl >/dev/null 2>&1; then
  ENV_HTTP_PORT="$(env_get HTTP_PORT)"
  HTTP_PORT_VALUE="${HTTP_PORT:-${ENV_HTTP_PORT:-80}}"
  HOST_HTTP_PORT="${HTTP_PORT_VALUE##*:}"
  [[ "$HOST_HTTP_PORT" =~ ^[0-9]+$ ]] || HOST_HTTP_PORT=80
  HEALTH_RETRIES="${HEALTH_RETRIES:-45}"

  if [ "$USE_HTTPS" = true ]; then
    ENV_HTTPS_PORT="$(env_get HTTPS_PORT)"
    HTTPS_PORT_VALUE="${HTTPS_PORT:-${ENV_HTTPS_PORT:-443}}"
    HOST_HTTPS_PORT="${HTTPS_PORT_VALUE##*:}"
    [[ "$HOST_HTTPS_PORT" =~ ^[0-9]+$ ]] || HOST_HTTPS_PORT=443

    HTTPS_CODE=""
    for _ in $(seq 1 "$HEALTH_RETRIES"); do
      HTTPS_CODE="$(curl -sS -o /dev/null -w '%{http_code}' --max-time 5 \
        --resolve "${DOMAIN}:${HOST_HTTPS_PORT}:127.0.0.1" \
        "https://${DOMAIN}:${HOST_HTTPS_PORT}/up" 2>/dev/null || true)"
      [ "$HTTPS_CODE" = "200" ] && break
      sleep 2
    done

    if [ "$HTTPS_CODE" != "200" ]; then
      fail "HTTPS health check failed for https://${DOMAIN}:${HOST_HTTPS_PORT}/up (HTTP ${HTTPS_CODE:-no response}) — inspect: docker compose -f compose.prod.yaml -f compose.prod.https.yaml ps && docker compose -f compose.prod.yaml -f compose.prod.https.yaml logs --tail=100 init app nginx"
    fi
    ok "Health check https://${DOMAIN}/up = 200"

    REDIRECT_CODE="$(curl -sS -o /dev/null -w '%{http_code}' --max-time 5 \
      "http://127.0.0.1:${HOST_HTTP_PORT}/up" 2>/dev/null || true)"
    case "$REDIRECT_CODE" in
      301|302|307|308)
        ok "HTTP→HTTPS redirect active on port ${HOST_HTTP_PORT} (${REDIRECT_CODE})"
        ;;
      *)
        fail "Expected HTTP→HTTPS redirect on port ${HOST_HTTP_PORT}, got HTTP ${REDIRECT_CODE:-no response}"
        ;;
    esac
  else
    HTTP_CODE=""
    for _ in $(seq 1 "$HEALTH_RETRIES"); do
      HTTP_CODE="$(curl -sS -o /dev/null -w '%{http_code}' --max-time 5 \
        "http://127.0.0.1:${HOST_HTTP_PORT}/up" 2>/dev/null || true)"
      [ "$HTTP_CODE" = "200" ] && break
      sleep 2
    done

    if [ "$HTTP_CODE" = "200" ]; then
      ok "Health check http://127.0.0.1:${HOST_HTTP_PORT}/up = $HTTP_CODE"
    else
      fail "Health check failed (HTTP ${HTTP_CODE:-no response}) — inspect: docker compose -f compose.prod.yaml ps && docker compose -f compose.prod.yaml logs --tail=100 init app nginx"
    fi
  fi
else
  warn "curl unavailable — skipping HTTP health check"
fi

# ──────────────────────────── Status ────────────────────────────
info "[6/6] Container status..."
"${COMPOSE[@]}" ps

# ──────────────────────────── Final ────────────────────────────
SITE_URL="$(env_get APP_URL)"
[ -n "$SITE_URL" ] || SITE_URL="http://$DOMAIN"
COMPOSE_DISPLAY="docker compose -f compose.prod.yaml"
[ "$USE_HTTPS" = true ] && COMPOSE_DISPLAY="$COMPOSE_DISPLAY -f compose.prod.https.yaml"

echo -e "\n${G}━━━ Deployment Complete ━━━${NC}"
echo -e "  ${B}Tag:${NC}   $IMAGE_TAG"
echo -e "  ${B}Site:${NC}  $SITE_URL"
echo -e "  ${B}Admin:${NC} ${SITE_URL%/}/admin"
echo -e ""
echo -e "  ${Y}First install only:${NC}"
echo -e "  - Seed once: $COMPOSE_DISPLAY exec app php artisan db:seed --force"
echo -e "  - Change the default admin password immediately (admin@monitoring.com / katasandi)."
echo -e ""
echo -e "  ${Y}Operations:${NC}"
echo -e "  - Logs:     $COMPOSE_DISPLAY logs -f app nginx queue scheduler"
echo -e "  - Status:   $COMPOSE_DISPLAY ps"
echo -e "  - Backups:  $BACKUP_DIR_VALUE (retention $BACKUP_RETENTION_DAYS_VALUE days)"
echo -e "  - Rollback: bash deploy/deploy.sh <previous-tag> (restore DB/storage backup if schema changed)"
echo -e ""
