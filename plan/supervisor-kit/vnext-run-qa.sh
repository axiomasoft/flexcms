#!/usr/bin/env bash
set -euo pipefail

# Canonical Docker QA runner for FlexCMS vNext (PHP 8.5.13 + Composer 2.11.4 + PG 17).
# Runs inside pinned flexcms-t01:p1 with host UID:GID and warm Composer cache.

IMAGE="${FLEXCMS_QA_IMAGE:-flexcms-t01:p1}"
REPO_DIR="$(pwd -P)"
COMPOSER_CACHE="${HOME}/.cache/composer"
COMPOSE_FILE="${REPO_DIR}/docker-compose.test.yml"

mkdir -p "${COMPOSER_CACHE}"

docker_exec() {
    docker run --rm \
        --user "$(id -u):$(id -g)" \
        --network host \
        -e HOME=/tmp \
        -e COMPOSER_HOME=/tmp/composer-cache \
        -e COMPOSER_CACHE_DIR=/tmp/composer-cache \
        -e APP_ENV=testing \
        -v "${REPO_DIR}:/repo" \
        -v "${COMPOSER_CACHE}:/tmp/composer-cache" \
        -w /repo \
        "${IMAGE}" \
        "$@"
}

ensure_pg() {
    if [[ ! -f "${COMPOSE_FILE}" ]]; then
        echo "ERROR: ${COMPOSE_FILE} not found" >&2
        exit 1
    fi
    if ! docker compose -f "${COMPOSE_FILE}" ps --status running --services 2>/dev/null | grep -q '^pg-app$'; then
        echo "==> Starting PG 17 test topology (${COMPOSE_FILE})"
        docker compose -f "${COMPOSE_FILE}" up -d --wait
    fi
}

cmd="${1:-qa}"
shift || true

case "${cmd}" in
    qa)
        echo "==> Running full QA suite inside ${IMAGE} (PHP 8.5.13)"
        docker_exec sh -eu -c '
            composer lint:check
            composer refactor:check
            composer analyse
            composer deps
            php tools/qa/check-blade-templates.php
            php tools/release/build-theme-tokens.php --source-root=.
            composer test:unit
            composer test:arch
            composer test:templates
        '
        if [[ -f "${REPO_DIR}/scripts/check-workflow-pins.py" ]]; then
            echo "==> Running ci-pins check on host"
            python3 "${REPO_DIR}/scripts/check-workflow-pins.py"
        fi
        ;;
    pg)
        ensure_pg
        if [[ $# -eq 0 ]]; then
            echo "==> Running default PG 17 test suites inside ${IMAGE}"
            docker_exec vendor/bin/phpunit --testsuite=filament,feature-cms,feature-studio,feature-chat,feature-store,acceptance-p6,performance
        else
            echo "==> Running targeted PG 17 PHPUnit inside ${IMAGE}: $*"
            docker_exec vendor/bin/phpunit "$@"
        fi
        ;;
    vendor-verify)
        echo "==> Running vendor integrity check inside ${IMAGE}"
        docker_exec sh -eu -c '
            if php -r '\''$c = json_decode(file_get_contents("composer.json"), true); exit(isset($c["scripts"]["vendor:verify"]) ? 0 : 1);'\''; then
                composer vendor:verify
            elif php -r '\''$c = json_decode(file_get_contents("composer.json"), true); exit(isset($c["scripts"]["corex:verify"]) ? 0 : 1);'\''; then
                composer corex:verify
            else
                echo "ERROR: neither vendor:verify nor corex:verify script found in composer.json" >&2
                exit 1
            fi
        '
        ;;
    exec)
        if [[ $# -eq 0 ]]; then
            echo "Usage: $0 exec <command> [args...]" >&2
            exit 2
        fi
        docker_exec "$@"
        ;;
    *)
        echo "Usage: $0 {qa|pg [phpunit-args...]|vendor-verify|exec <cmd...>}" >&2
        exit 2
        ;;
esac
