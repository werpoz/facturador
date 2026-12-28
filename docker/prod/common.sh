# Shared by backup.sh and restore.sh
cd "$(dirname "$0")/../.."
ENV_PATH="${ENV_PATH:-docker/prod/app.env}"
[ -f "$ENV_PATH" ] || { echo "Missing environment file: $ENV_PATH" >&2; exit 1; }
# The containers must read the same file Compose interpolates from
export ENV_FILE="${ENV_FILE:-$ENV_PATH}"

compose() {
    docker compose --env-file "$ENV_PATH" -f compose.prod.yaml "$@"
}
