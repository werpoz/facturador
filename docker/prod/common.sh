# Shared by backup.sh and restore.sh
cd "$(dirname "$0")/../.."
ENV_PATH="${ENV_PATH:-docker/prod/app.env}"
[ -f "$ENV_PATH" ] || { echo "Missing environment file: $ENV_PATH" >&2; exit 1; }

compose() {
    docker compose --env-file "$ENV_PATH" -f compose.prod.yaml "$@"
}
