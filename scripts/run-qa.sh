#!/usr/bin/env bash
set -euo pipefail

# Canonical Docker QA runner for FlexCMS (PHP 8.5 + Composer 2 + PostgreSQL 17).
# Runs inside the pinned QA image with host UID:GID and warm Composer cache.

IMAGE="${FLEXCMS_QA_IMAGE:-flexcms-t01:p1}"
REPO_DIR="$(pwd -P)"
COMPOSER_CACHE="${HOME}/.cache/composer"
COMPOSE_FILE="${REPO_DIR}/docker-compose.test.yml"

mkdir -p "${COMPOSER_CACHE}"

if docker info -f '{{.SecurityOptions}}' 2>/dev/null | grep -q 'rootless'; then
    CONTAINER_USER="0:0"
else
    CONTAINER_USER="$(id -u):$(id -g)"
fi

docker_exec() {
    local -a revision=()
    # A linked worktree's .git file points outside the container mount.
    if [[ -f "${REPO_DIR}/.git" ]]; then
        revision=(-e "FLEXCMS_QA_REVISION=$(git rev-parse HEAD)")
    fi
    docker run --rm \
        "${revision[@]}" \
        --user "${CONTAINER_USER}" \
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
        echo "==> Starting PostgreSQL 17 test topology (${COMPOSE_FILE})"
        docker compose -f "${COMPOSE_FILE}" up -d --wait
    fi
}

cmd="${1:-qa}"
shift || true

# A database has only one installation of ltree. Independent schema names do not
# isolate migrations that install the extension and drop the owning schema.
if [[ "${cmd}" == pg || "${cmd}" == editor || "${cmd}" == http || "${cmd}" == qa ]]; then
    exec 9>"${HOME}/.cache/flexcms-test-pg.lock"
    flock -w 1800 9 || { echo "Test PostgreSQL topology is busy" >&2; exit 1; }
fi

case "${cmd}" in
    qa)
        echo "==> Running full QA suite inside ${IMAGE}"
        mkdir -p build
        reports=$(mktemp -d build/qa.XXXXXX)
        trap 'rm -f "$reports"/{unit,arch,templates}.xml && rmdir "$reports"' EXIT
        docker_exec sh -eu -c '
            composer lint:check
            composer refactor:check
            composer analyse
            composer deps
            php tools/qa/check-blade-templates.php
            php tools/qa/package-reference.php --check
            php tools/performance/artifacts-test.php
            php tools/release/build-theme-tokens.php --source-root=.
            composer test:unit -- --log-junit "$1/unit.xml"
            composer test:arch -- --log-junit "$1/arch.xml"
            composer test:octane
            composer test:templates -- --log-junit "$1/templates.xml"
        ' _ "$reports"
        for suite in unit arch templates; do
            python3 -B tools/qa/review.py --junit "$suite" "$reports/$suite.xml"
        done
        tools/bin/ctx verify
        python3 tools/qa/doc-links.py
        python3 -B tools/qa/review_test.py
        python3 -B tools/performance/suite_test.py
        python3 -B tools/performance/regression_test.py
        python3 -B tools/performance/profile_test.py
        if [[ -f "${REPO_DIR}/scripts/check-workflow-pins.py" ]]; then
            echo "==> Running ci-pins check on host"
            python3 "${REPO_DIR}/scripts/check-workflow-pins.py"
        fi
        ;;
    review)
        [[ -n "${1:-}" && ($# == 1 || ($# == 2 && "$2" == --check)) ]] || {
            echo "Usage: scripts/run-qa.sh review <PR-base> [--check]" >&2
            exit 2
        }
        head=$(git rev-parse HEAD)
        python3 -B tools/qa/review.py --base="$1"
        echo "Local checks for $head pending: vendor-verify qa pg. Release builds and risk-specific checks are separate."
        if [[ "${2:-}" == --check ]]; then
            for check in vendor-verify qa pg; do
                "$0" "$check" || { echo "FAILED $check for $head" >&2; exit 1; }
                [[ "$head" == "$(git rev-parse HEAD)" && -z "$(git status --porcelain)" ]] || {
                    echo "Tested checkout changed during $check" >&2
                    exit 1
                }
                echo "PASS $check for $head"
            done
        fi
        ;;
    editor)
        ensure_pg >&2
        bash tools/performance/editor/run.sh "$@"
        ;;
    http)
        ensure_pg >&2
        python3 tools/performance/public_http.py "$@"
        ;;
    pg)
        ensure_pg
        if [[ $# -eq 0 ]]; then
            echo "==> Running PostgreSQL 17 test suites inside ${IMAGE}"
            mkdir -p build
            report=$(mktemp build/pg.XXXXXX)
            trap 'rm -f "$report"' EXIT
            docker_exec vendor/bin/phpunit --log-junit "$report" --testsuite=filament,feature-cms,feature-studio,feature-chat,acceptance-journeys,performance
            python3 -B tools/qa/review.py --junit pg "$report"
        else
            echo "==> Running targeted PostgreSQL 17 PHPUnit inside ${IMAGE}: $*"
            docker_exec vendor/bin/phpunit "$@"
        fi
        ;;
    vendor-verify)
        echo "==> Running vendor integrity check inside ${IMAGE}"
        docker_exec composer vendor:verify
        ;;
    exec)
        if [[ $# -eq 0 ]]; then
            echo "Usage: $0 exec <command> [args...]" >&2
            exit 2
        fi
        docker_exec "$@"
        ;;
    *)
        echo "Usage: $0 {qa|review <PR-base> [--check]|http|editor [1|50|150] [--cached]|pg [phpunit-args...]|vendor-verify|exec <cmd...>}" >&2
        exit 2
        ;;
esac
