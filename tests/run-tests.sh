#!/usr/bin/env bash

set -euo pipefail

MODE="automated"
KEEP_ENVIRONMENT=false
ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DEV_DIR="$ROOT_DIR/dev"
SINGLE_SITE_PORT="${PENN_ONETRUST_SINGLE_PORT:-18081}"
SUBDIRECTORY_PORT="${PENN_ONETRUST_SUBDIRECTORY_PORT:-18080}"
SUBDOMAIN_PORT="${PENN_ONETRUST_SUBDOMAIN_PORT:-18082}"

export PENN_ONETRUST_SINGLE_PORT="$SINGLE_SITE_PORT"
export PENN_ONETRUST_SUBDIRECTORY_PORT="$SUBDIRECTORY_PORT"
export PENN_ONETRUST_SUBDOMAIN_PORT="$SUBDOMAIN_PORT"

usage() {
    cat <<'EOF'
Usage: tests/run-tests.sh [--mode automated|single|subdirectory|subdomain|all|manual] [--keep-environment]
EOF
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --mode)
            MODE="$2"
            shift 2
            ;;
        --keep-environment)
            KEEP_ENVIRONMENT=true
            shift
            ;;
        --help|-h)
            usage
            exit 0
            ;;
        *)
            usage >&2
            exit 2
            ;;
    esac
done

case "$MODE" in automated|single|subdirectory|subdomain|all|manual) ;; *) usage >&2; exit 2 ;; esac

run() {
    printf '> '
    printf '%q ' "$@"
    printf '\n'
    "$@"
}

compose() {
    run docker compose "$@"
}

http_check() {
    printf '> GET %s\n' "$1"
    curl --fail --location --silent --show-error --output /dev/null "$1"
}

cleanup() {
    if [[ "$KEEP_ENVIRONMENT" == false && -n "${ACTIVE_COMPOSE[*]:-}" ]]; then
        compose "${ACTIVE_COMPOSE[@]}" down -v --remove-orphans
    fi

    return 0
}

automated_checks() {
    run docker run --rm -v "$ROOT_DIR:/workspace" -w /workspace/dev composer:2 composer install --no-interaction --no-progress
    run docker run --rm -v "$ROOT_DIR:/workspace" -w /workspace/dev composer:2 composer test -- --testdox
    run docker run --rm -v "$ROOT_DIR:/workspace" -w /workspace php:8.3-cli sh -lc 'php -l plugin/penn-onetrust.php && php -l plugin/includes/admin.php && php -l plugin/includes/network-admin.php && find plugin/includes/embed -name "*.php" -print0 | xargs -0 -n1 php -l'
    run git -C "$ROOT_DIR" -c core.whitespace=cr-at-eol diff --check
}

single_site_smoke_test() {
    ACTIVE_COMPOSE=(-p penn-onetrust-test-single -f "$DEV_DIR/docker/docker-compose.yml" -f "$DEV_DIR/docker/docker-compose.single-site.yml")
    compose "${ACTIVE_COMPOSE[@]}" down -v --remove-orphans
    compose "${ACTIVE_COMPOSE[@]}" up -d --wait
    compose "${ACTIVE_COMPOSE[@]}" run --rm wpcli core install --url="http://localhost:$SINGLE_SITE_PORT" --title="Penn OneTrust Single Site" --admin_user=admin --admin_password=local-password --admin_email=admin@example.test --skip-email
    compose "${ACTIVE_COMPOSE[@]}" run --rm wpcli plugin activate penn-onetrust
    compose "${ACTIVE_COMPOSE[@]}" run --rm wpcli plugin is-active penn-onetrust
    http_check "http://localhost:$SINGLE_SITE_PORT"
    cleanup
    ACTIVE_COMPOSE=()
}

subdirectory_smoke_test() {
    ACTIVE_COMPOSE=(-p penn-onetrust-test-subdirectory -f "$DEV_DIR/docker/docker-compose.yml")
    compose "${ACTIVE_COMPOSE[@]}" down -v --remove-orphans
    compose "${ACTIVE_COMPOSE[@]}" up -d --wait
    compose "${ACTIVE_COMPOSE[@]}" run --rm wpcli core install --url="http://localhost:$SUBDIRECTORY_PORT" --title="Penn OneTrust Subdirectory Network" --admin_user=admin --admin_password=local-password --admin_email=admin@example.test --skip-email
    compose "${ACTIVE_COMPOSE[@]}" run --rm wpcli core multisite-convert --title="Penn OneTrust Subdirectory Network" --base=/
    compose "${ACTIVE_COMPOSE[@]}" restart wordpress nginx
    compose "${ACTIVE_COMPOSE[@]}" run --rm wpcli plugin activate penn-onetrust --network
    compose "${ACTIVE_COMPOSE[@]}" run --rm wpcli site create --slug=video-lab --title="Video Lab"
    compose "${ACTIVE_COMPOSE[@]}" run --rm wpcli plugin is-active penn-onetrust --network
    http_check "http://localhost:$SUBDIRECTORY_PORT"
    http_check "http://localhost:$SUBDIRECTORY_PORT/video-lab/"
    cleanup
    ACTIVE_COMPOSE=()
}

subdomain_smoke_test() {
    ACTIVE_COMPOSE=(-p penn-onetrust-test-subdomain -f "$DEV_DIR/docker/docker-compose.yml" -f "$DEV_DIR/docker/docker-compose.subdomain.yml")
    compose "${ACTIVE_COMPOSE[@]}" down -v --remove-orphans
    compose "${ACTIVE_COMPOSE[@]}" up -d --wait
    compose "${ACTIVE_COMPOSE[@]}" run --rm wpcli core multisite-install --url="http://penn-onetrust.lvh.me:$SUBDOMAIN_PORT" --subdomains --title="Penn OneTrust Subdomain Network" --admin_user=admin --admin_password=local-password --admin_email=admin@example.test --skip-email
    compose "${ACTIVE_COMPOSE[@]}" run --rm wpcli plugin activate penn-onetrust --network
    compose "${ACTIVE_COMPOSE[@]}" run --rm wpcli site create --slug=video-lab --title="Video Lab"
    compose "${ACTIVE_COMPOSE[@]}" run --rm wpcli plugin is-active penn-onetrust --network
    http_check "http://penn-onetrust.lvh.me:$SUBDOMAIN_PORT"
    http_check "http://video-lab.penn-onetrust.lvh.me:$SUBDOMAIN_PORT"
    cleanup
    ACTIVE_COMPOSE=()
}

trap cleanup EXIT
cd "$ROOT_DIR"

if [[ "$MODE" == manual ]]; then
    printf 'Run the browser and deployment gates in tests/MANUAL_TESTS.md.\n'
    exit 0
fi

automated_checks
[[ "$MODE" == single || "$MODE" == all ]] && single_site_smoke_test
[[ "$MODE" == subdirectory || "$MODE" == all ]] && subdirectory_smoke_test
[[ "$MODE" == subdomain || "$MODE" == all ]] && subdomain_smoke_test