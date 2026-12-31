#!/usr/bin/env bash
# Replaces the database with a backup and copies its files back.
# Usage: docker/prod/restore.sh backups/20260101-030000 --yes
set -euo pipefail
[ $# -ge 1 ] || { echo "Usage: $0 <backup directory> --yes" >&2; exit 1; }
source_dir="$(cd "$1" && pwd)"
confirm="${2:-}"
. "$(dirname "$0")/common.sh"

gzip -t "$source_dir/database.sql.gz" "$source_dir/storage.tar.gz"
[ "$confirm" = "--yes" ] || { echo "This overwrites the current database. Run again with --yes." >&2; exit 1; }

compose stop app queue scheduler
compose up -d --wait db
# One transaction: if the dump fails halfway, the current database stays as it was
{ echo 'drop schema public cascade; create schema public;'; gunzip -c "$source_dir/database.sql.gz"; } \
    | compose exec -T db sh -c 'exec psql -q -v ON_ERROR_STOP=1 --single-transaction -U "$POSTGRES_USER" -d "$POSTGRES_DB"' > /dev/null
compose run --rm --no-deps -T --entrypoint tar app -C /app/storage -xzf - < "$source_dir/storage.tar.gz"
compose up -d
echo "Restored from $source_dir"
