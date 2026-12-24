#!/bin/bash

# Backup the production PostgreSQL database and Laravel storage volume.
#
# Usage:
#   bash deploy/backup.sh
#
# Environment variables:
#   BACKUP_DIR              Backup directory (default: <app>/backups)
#   BACKUP_RETENTION_DAYS   Delete backups older than N days (default: 14, 0 = keep)
#   BACKUP_OFFSITE_HOOK     Optional executable called as:
#                           HOOK <backup_dir> <stamp> <db_file> <storage_file>
#
# Run on the server from the repository checkout. Docker Compose credentials
# come from .env, so no database password appears on the command line.

set -Eeuo pipefail

APP_DIR="$(cd "$(dirname "$0")/.." && pwd)"
BACKUP_DIR="${BACKUP_DIR:-$APP_DIR/backups}"
RETENTION_DAYS="${BACKUP_RETENTION_DAYS:-14}"
COMPOSE_FILE="$APP_DIR/compose.prod.yaml"

R='\033[0;31m'; G='\033[0;32m'; Y='\033[1;33m'; B='\033[1;34m'; NC='\033[0m'
info() { echo -e "${B}[${G}INFO${B}]${NC} $1"; }
ok()   { echo -e "${B}[${G} OK ${B}]${NC} $1"; }
warn() { echo -e "${B}[${Y}WARN${B}]${NC} $1"; }
fail() { echo -e "${B}[${R}FAIL${B}]${NC} $1"; exit 1; }

require() {
  command -v "$1" >/dev/null 2>&1 || fail "Required command not found: $1"
}

[[ "$RETENTION_DAYS" =~ ^[0-9]+$ ]] || fail "BACKUP_RETENTION_DAYS must be a non-negative integer"

require docker
require gzip
docker compose version >/dev/null 2>&1 || fail "Docker Compose v2 plugin is required (docker compose)"
[ -f "$COMPOSE_FILE" ] || fail "Missing $COMPOSE_FILE"

cd "$APP_DIR" || fail "Cannot cd to $APP_DIR"
COMPOSE=(docker compose -f "$COMPOSE_FILE")

if ! "${COMPOSE[@]}" ps --status running --services 2>/dev/null | grep -qx db; then
  warn "Database container is not running — skipping backup"
  exit 0
fi

mkdir -p "$BACKUP_DIR"
chmod 700 "$BACKUP_DIR"

# Serialize cron and pre-deploy backups. The lock is released when the script exits.
if command -v flock >/dev/null 2>&1; then
  exec 9>"$BACKUP_DIR/.backup.lock"
  flock -w 120 9 || fail "Another backup is already running"
fi

STAMP="$(date +%Y%m%d-%H%M%S)"
DB_FILE="$BACKUP_DIR/cctv-${STAMP}.sql.gz"
STORAGE_FILE="$BACKUP_DIR/storage-${STAMP}.tar.gz"
DB_TMP="$DB_FILE.tmp"
STORAGE_TMP="$STORAGE_FILE.tmp"
trap 'rm -f "$DB_TMP" "$STORAGE_TMP"' EXIT

info "Dumping PostgreSQL database..."
if ! "${COMPOSE[@]}" exec -T db sh -c 'pg_dump -U "$POSTGRES_USER" "$POSTGRES_DB"' | gzip -c > "$DB_TMP"; then
  fail "Database backup failed"
fi
if [ ! -s "$DB_TMP" ] || ! gzip -t "$DB_TMP"; then
  fail "Database backup produced an invalid archive"
fi
mv "$DB_TMP" "$DB_FILE"
chmod 600 "$DB_FILE"
ok "Database backup: $DB_FILE"

if "${COMPOSE[@]}" ps --status running --services 2>/dev/null | grep -qx app; then
  info "Archiving storage volume..."
  # Exclude reproducible framework caches/views and logs. Concurrent writes to
  # cameras.json can make GNU tar return 1 ("file changed as we read it"), so
  # accept that specific warning only after validating the gzip stream.
  set +e
  "${COMPOSE[@]}" exec -T app tar -C /var/www/html/storage \
    --exclude='./framework/cache/*' \
    --exclude='./framework/views/*' \
    --exclude='./logs/*' \
    --warning=no-file-changed \
    -czf - . > "$STORAGE_TMP"
  tar_status=$?
  set -e

  if [ "$tar_status" -ne 0 ] && [ "$tar_status" -ne 1 ]; then
    fail "Storage backup failed (tar exit $tar_status)"
  fi
  if [ ! -s "$STORAGE_TMP" ] || ! gzip -t "$STORAGE_TMP"; then
    fail "Storage backup produced an invalid archive"
  fi
  mv "$STORAGE_TMP" "$STORAGE_FILE"
  chmod 600 "$STORAGE_FILE"
  ok "Storage backup: $STORAGE_FILE"
else
  warn "app container is not running — skipping storage backup"
  STORAGE_FILE=""
fi

if [ "$RETENTION_DAYS" -gt 0 ]; then
  info "Pruning backups older than ${RETENTION_DAYS} days..."
  find "$BACKUP_DIR" -maxdepth 1 -type f \
    \( -name 'cctv-*.sql.gz' -o -name 'storage-*.tar.gz' \) \
    -mtime +"$RETENTION_DAYS" -print -delete || true
fi

if [ -n "${BACKUP_OFFSITE_HOOK:-}" ]; then
  [ -x "$BACKUP_OFFSITE_HOOK" ] || fail "BACKUP_OFFSITE_HOOK is not executable: $BACKUP_OFFSITE_HOOK"
  info "Running offsite backup hook..."
  "$BACKUP_OFFSITE_HOOK" "$BACKUP_DIR" "$STAMP" "$DB_FILE" "$STORAGE_FILE" || fail "Offsite backup hook failed"
  ok "Offsite backup hook completed"
fi

echo -e "\n${G}Backup complete:${NC} $BACKUP_DIR"
