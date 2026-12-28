#!/usr/bin/env bash
# Dumps the database and the stored files (XML, CDR, logos). APP_KEY is deliberately left out.
# Usage: docker/prod/backup.sh    (BACKUP_DIR, KEEP_DAYS and ENV_PATH can be overridden)
set -euo pipefail
umask 077
. "$(dirname "$0")/common.sh"

BACKUP_DIR="${BACKUP_DIR:-backups}"
KEEP_DAYS="${KEEP_DAYS:-14}"
target="$BACKUP_DIR/$(date +%Y%m%d-%H%M%S)"
mkdir -p "$target.partial"
trap 'rm -rf "$target.partial"' EXIT

# The database goes first: every document it references already has its files on disk
compose exec -T db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysqldump -uroot --single-transaction --routines \
    --no-tablespaces --add-drop-database --databases "$MYSQL_DATABASE"' | gzip > "$target.partial/database.sql.gz"
compose exec -T app tar -C /app/storage -czf - app > "$target.partial/storage.tar.gz"

gzip -t "$target.partial/database.sql.gz" "$target.partial/storage.tar.gz"
mv "$target.partial" "$target"

find "$BACKUP_DIR" -mindepth 1 -maxdepth 1 -type d -name '20??????-??????' -mtime +"$KEEP_DAYS" -exec rm -rf {} +
echo "Backup ready: $target"
