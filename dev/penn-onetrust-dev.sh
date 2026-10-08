#!/usr/bin/env bash

set -euo pipefail

ACTION="start"
MODE="single"
TEST_MODE="automated"
KEEP_ENVIRONMENT=false
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT_DIR="$(cd "$SCRIPT_DIR/.." && pwd)"
DOCKER_DIR="$SCRIPT_DIR/docker"
WP_ARGS=()

usage() {
    cat <<'EOF'
Usage: dev/penn-onetrust-dev.sh [options] [-- wp-cli arguments]

Actions: start, stop, status, logs, wpcli, test
Modes: single, subdirectory, subdomain

Examples:
  ./dev/penn-onetrust-dev.sh --mode single
  ./dev/penn-onetrust-dev.sh --action logs --mode subdomain
  ./dev/penn-onetrust-dev.sh --action wpcli --mode single -- plugin list
  ./dev/penn-onetrust-dev.sh --action test --test-mode all --keep-environment
EOF
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --action) ACTION="$2"; shift 2 ;;
        --mode) MODE="$2"; shift 2 ;;
        --test-mode) TEST_MODE="$2"; shift 2 ;;
        --keep-environment) KEEP_ENVIRONMENT=true; shift ;;
        --help|-h) usage; exit 0 ;;
        --) shift; WP_ARGS=("$@"); break ;;
        *) usage >&2; exit 2 ;;
    esac
done

case "$ACTION" in start|stop|status|logs|wpcli|test) ;; *) usage >&2; exit 2 ;; esac
case "$MODE" in single|subdirectory|subdomain) ;; *) usage >&2; exit 2 ;; esac
case "$TEST_MODE" in automated|single|subdirectory|subdomain|all) ;; *) usage >&2; exit 2 ;; esac

case "$MODE" in
    single)
        PROJECT="penn-onetrust-single"
        URL="http://localhost:8081"
        NETWORK=false
        COMPOSE_FILES=("$DOCKER_DIR/docker-compose.yml" "$DOCKER_DIR/docker-compose.single-site.yml")
        ;;
    subdirectory)
        PROJECT="penn-onetrust-subdirectory"
        URL="http://localhost:8080"
        NETWORK=true
        COMPOSE_FILES=("$DOCKER_DIR/docker-compose.yml")
        ;;
    subdomain)
        PROJECT="penn-onetrust-subdomain"
        URL="http://penn-onetrust.lvh.me:8082"
        NETWORK=true
        COMPOSE_FILES=("$DOCKER_DIR/docker-compose.yml" "$DOCKER_DIR/docker-compose.subdomain.yml")
        ;;
esac

compose_args=(-p "$PROJECT")
for compose_file in "${COMPOSE_FILES[@]}"; do
    compose_args+=(-f "$compose_file")
done

compose() {
    docker compose "${compose_args[@]}" "$@"
}

wp() {
    compose run --rm wpcli "$@"
}

wp_quiet() {
    compose run --rm wpcli "$@" >/dev/null 2>&1
}

start_environment() {
    compose up -d --wait

    if ! wp_quiet core is-installed; then
        if [[ "$MODE" == subdomain ]]; then
            wp core multisite-install --url="$URL" --subdomains --title="Penn OneTrust Local" --admin_user=admin --admin_password=local-password --admin_email=admin@example.test --skip-email
        else
            wp core install --url="$URL" --title="Penn OneTrust Local" --admin_user=admin --admin_password=local-password --admin_email=admin@example.test --skip-email
        fi
    fi

    if [[ "$MODE" == subdirectory ]] && ! wp_quiet core is-installed --network; then
        wp core multisite-convert --title="Penn OneTrust Local" --base=/
        compose restart wordpress nginx
    fi

    activation_args=(plugin is-active penn-onetrust)
    [[ "$NETWORK" == true ]] && activation_args+=(--network)
    if ! wp_quiet "${activation_args[@]}"; then
        activation_args[1]=activate
        wp "${activation_args[@]}"
    fi

    printf 'Ready: %s/wp-admin/\n' "$URL"
    printf 'Local administrator: admin / local-password\n'
}

case "$ACTION" in
    start) start_environment ;;
    stop) compose --profile tools down -v --remove-orphans ;;
    status) compose ps ;;
    logs) compose logs -f wordpress nginx ;;
    wpcli)
        [[ ${#WP_ARGS[@]} -gt 0 ]] || { printf 'Specify WP-CLI arguments after --.\n' >&2; exit 2; }
        wp "${WP_ARGS[@]}"
        ;;
    test)
        test_args=(--mode "$TEST_MODE")
        [[ "$KEEP_ENVIRONMENT" == true ]] && test_args+=(--keep-environment)
        "$ROOT_DIR/tests/run-tests.sh" "${test_args[@]}"
        ;;
esac