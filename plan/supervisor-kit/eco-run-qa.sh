#!/usr/bin/env bash
set -euo pipefail

# Canonical multi-repo QA wrapper for FlexCMS + FlexCRM unification (P01-P14).
# Usage:
#   plan/supervisor-kit/eco-run-qa.sh --repo flexcms {qa|pg|vendor-verify|exec ...}
#   plan/supervisor-kit/eco-run-qa.sh --repo flexcrm {gate|unit|phpstan|deptrac|exec ...}

REPO=""
if [[ "${1:-}" == "--repo" && -n "${2:-}" ]]; then
  REPO="$2"
  shift 2
else
  echo "ERROR: --repo {flexcms|flexcrm} is required" >&2
  exit 2
fi

SUITE="${1:-}"
if [[ -z "$SUITE" ]]; then
  echo "ERROR: suite name is required" >&2
  exit 2
fi
shift

WORK_DIR="$(pwd -P)"
HOST_UID="$(id -u)"
HOST_GID="$(id -g)"
COMPOSER_CACHE="${HOME}/.cache/composer"
mkdir -p "${COMPOSER_CACHE}"

GIT_MOUNTS=()
collect_git_mounts() {
  GIT_MOUNTS=()
  if [[ -f "${WORK_DIR}/.git" ]]; then
    local git_dir_raw git_dir_abs common_git
    git_dir_raw="$(sed -n 's/^gitdir:[[:space:]]*//p' "${WORK_DIR}/.git" | head -n 1)"
    if [[ -n "$git_dir_raw" ]]; then
      if [[ "$git_dir_raw" != /* ]]; then
        git_dir_abs="$(cd "${WORK_DIR}" && realpath "$git_dir_raw")"
      else
        git_dir_abs="$git_dir_raw"
      fi
      common_git="$(git -C "${WORK_DIR}" rev-parse --git-common-dir 2>/dev/null || true)"
      if [[ -n "$common_git" ]]; then
        if [[ "$common_git" != /* ]]; then
          common_git="$(cd "${WORK_DIR}" && realpath "$common_git")"
        fi
        GIT_MOUNTS+=(-v "${common_git}:${common_git}:ro")
      fi
      if [[ -d "$git_dir_abs" && "$git_dir_abs" != "${common_git:-}" ]]; then
        GIT_MOUNTS+=(-v "${git_dir_abs}:${git_dir_abs}:ro")
      fi
    fi
  fi
}

EXTRA_MOUNTS=()
EXTRA_ENVS=()
collect_eco_env_mounts() {
  EXTRA_MOUNTS=()
  EXTRA_ENVS=()
  if [[ -n "${ECO_ARTIFACTS_DIR:-}" && -d "${ECO_ARTIFACTS_DIR}" ]]; then
    local art_abs
    art_abs="$(realpath "${ECO_ARTIFACTS_DIR}")"
    EXTRA_MOUNTS+=(-v "${art_abs}:${art_abs}:ro")
    EXTRA_ENVS+=(-e "ECO_ARTIFACTS_DIR=${art_abs}")
  fi
  if [[ -n "${ECO_SIGNING_KEY:-}" && -f "${ECO_SIGNING_KEY}" ]]; then
    local key_abs key_dir
    key_abs="$(realpath "${ECO_SIGNING_KEY}")"
    key_dir="$(dirname "${key_abs}")"
    EXTRA_MOUNTS+=(-v "${key_dir}:${key_dir}:ro")
    EXTRA_ENVS+=(-e "ECO_SIGNING_KEY=${key_abs}")
  fi
  if [[ -n "${ECO_SIGNING_PUB:-}" && -f "${ECO_SIGNING_PUB}" ]]; then
    local pub_abs pub_dir
    pub_abs="$(realpath "${ECO_SIGNING_PUB}")"
    pub_dir="$(dirname "${pub_abs}")"
    if [[ "${pub_dir}" != "$(dirname "${ECO_SIGNING_KEY:-/nonexistent}")" ]]; then
      EXTRA_MOUNTS+=(-v "${pub_dir}:${pub_dir}:ro")
    fi
    EXTRA_ENVS+=(-e "ECO_SIGNING_PUB=${pub_abs}")
  fi
}

docker_run_in_image() {
  local image="$1"
  shift
  collect_git_mounts
  collect_eco_env_mounts
  docker run --rm \
    --entrypoint "" \
    --user "${HOST_UID}:${HOST_GID}" \
    --network host \
    -e HOME=/tmp \
    -e COMPOSER_HOME=/tmp/composer-cache \
    -e COMPOSER_CACHE_DIR=/tmp/composer-cache \
    -e APP_ENV=testing \
    -v "${COMPOSER_CACHE}:/tmp/composer-cache" \
    -v "${WORK_DIR}:/repo" \
    "${GIT_MOUNTS[@]}" \
    "${EXTRA_MOUNTS[@]}" \
    "${EXTRA_ENVS[@]}" \
    -w /repo \
    "$image" \
    "$@"
}

case "$REPO" in
  flexcms)
    IMAGE="${FLEXCMS_QA_IMAGE:-flexcms-t01:p1}"
    export COMPOSE_PROJECT_NAME="${FLEXCMS_PG_PROJECT:-flexcms-test}"
    COMPOSE_FILE="${WORK_DIR}/docker-compose.test.yml"
    case "$SUITE" in
      qa)
        docker_run_in_image "$IMAGE" sh -eu -c '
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
        if [[ -f "${WORK_DIR}/scripts/check-workflow-pins.py" ]]; then
          python3 "${WORK_DIR}/scripts/check-workflow-pins.py"
        fi
        ;;
      pg)
        if [[ ! -f "${COMPOSE_FILE}" ]]; then
          echo "ERROR: ${COMPOSE_FILE} not found" >&2
          exit 1
        fi
        if ! docker compose -p "${COMPOSE_PROJECT_NAME}" -f "${COMPOSE_FILE}" ps --status running --services 2>/dev/null | grep -q '^pg-app$'; then
          docker compose -p "${COMPOSE_PROJECT_NAME}" -f "${COMPOSE_FILE}" up -d --wait
        fi
        if [[ $# -eq 0 ]]; then
          docker_run_in_image "$IMAGE" vendor/bin/phpunit --testsuite=filament,feature-cms,feature-studio,feature-chat,feature-store,acceptance-journeys,performance
        else
          docker_run_in_image "$IMAGE" vendor/bin/phpunit "$@"
        fi
        ;;
      vendor-verify)
        docker_run_in_image "$IMAGE" composer vendor:verify
        ;;
      exec)
        docker_run_in_image "$IMAGE" "$@"
        ;;
      *)
        echo "ERROR: unknown flexcms suite: $SUITE" >&2
        exit 2
        ;;
    esac
    ;;
  flexcrm)
    IMAGE="${FLEXCRM_QA_IMAGE:-flexcrm-dev-crm-http:latest}"
    export FLEXCRM_PROFILE="${FLEXCRM_PROFILE:-full}"
    if [[ "${FLEXCRM_USE_HOST_PHP:-0}" == "1" ]]; then
      case "$SUITE" in
        gate)
          exec "$WORK_DIR/tools/bin/gate" --mode=full "$@"
          ;;
        unit)
          exec php vendor/bin/phpunit "$@"
          ;;
        phpstan)
          exec php tools/vendor/bin/phpstan analyse -c tools/phpstan/phpstan.neon "$@"
          ;;
        deptrac)
          exec php tools/vendor/bin/deptrac analyse --config-file=tools/deptrac/layers.yaml "$@"
          ;;
        exec)
          exec "$@"
          ;;
        *)
          echo "ERROR: unknown flexcrm suite: $SUITE" >&2
          exit 2
          ;;
      esac
    else
      collect_git_mounts
      collect_eco_env_mounts
      case "$SUITE" in
        gate)
          exec docker run --rm \
            --entrypoint "" \
            --user "${HOST_UID}:${HOST_GID}" \
            --network host \
            -e HOME=/tmp \
            -e COMPOSER_HOME=/tmp/composer-cache \
            -e COMPOSER_CACHE_DIR=/tmp/composer-cache \
            -e APP_ENV=testing \
            -e "FLEXCRM_PROFILE=${FLEXCRM_PROFILE}" \
            -e FLEXCRM_GATE_PHP=php \
            -v "${COMPOSER_CACHE}:/tmp/composer-cache" \
            -v "${WORK_DIR}:/repo" \
            "${GIT_MOUNTS[@]}" \
            "${EXTRA_MOUNTS[@]}" \
            "${EXTRA_ENVS[@]}" \
            -w /repo \
            "$IMAGE" \
            tools/bin/gate --mode=full "$@"
          ;;
        unit)
          exec docker run --rm \
            --entrypoint "" \
            --user "${HOST_UID}:${HOST_GID}" \
            --network host \
            -e HOME=/tmp \
            -e COMPOSER_HOME=/tmp/composer-cache \
            -e COMPOSER_CACHE_DIR=/tmp/composer-cache \
            -e APP_ENV=testing \
            -e "FLEXCRM_PROFILE=${FLEXCRM_PROFILE}" \
            -v "${COMPOSER_CACHE}:/tmp/composer-cache" \
            -v "${WORK_DIR}:/repo" \
            "${GIT_MOUNTS[@]}" \
            "${EXTRA_MOUNTS[@]}" \
            "${EXTRA_ENVS[@]}" \
            -w /repo \
            "$IMAGE" \
            php vendor/bin/phpunit "$@"
          ;;
        phpstan)
          exec docker run --rm \
            --entrypoint "" \
            --user "${HOST_UID}:${HOST_GID}" \
            --network host \
            -e HOME=/tmp \
            -e COMPOSER_HOME=/tmp/composer-cache \
            -e COMPOSER_CACHE_DIR=/tmp/composer-cache \
            -e APP_ENV=testing \
            -e "FLEXCRM_PROFILE=${FLEXCRM_PROFILE}" \
            -v "${COMPOSER_CACHE}:/tmp/composer-cache" \
            -v "${WORK_DIR}:/repo" \
            "${GIT_MOUNTS[@]}" \
            "${EXTRA_MOUNTS[@]}" \
            "${EXTRA_ENVS[@]}" \
            -w /repo \
            "$IMAGE" \
            php tools/vendor/bin/phpstan analyse -c tools/phpstan/phpstan.neon "$@"
          ;;
        deptrac)
          exec docker run --rm \
            --entrypoint "" \
            --user "${HOST_UID}:${HOST_GID}" \
            --network host \
            -e HOME=/tmp \
            -e COMPOSER_HOME=/tmp/composer-cache \
            -e COMPOSER_CACHE_DIR=/tmp/composer-cache \
            -e APP_ENV=testing \
            -e "FLEXCRM_PROFILE=${FLEXCRM_PROFILE}" \
            -v "${COMPOSER_CACHE}:/tmp/composer-cache" \
            -v "${WORK_DIR}:/repo" \
            "${GIT_MOUNTS[@]}" \
            "${EXTRA_MOUNTS[@]}" \
            "${EXTRA_ENVS[@]}" \
            -w /repo \
            "$IMAGE" \
            php tools/vendor/bin/deptrac analyse --config-file=tools/deptrac/layers.yaml "$@"
          ;;
        exec)
          exec docker run --rm \
            --entrypoint "" \
            --user "${HOST_UID}:${HOST_GID}" \
            --network host \
            -e HOME=/tmp \
            -e COMPOSER_HOME=/tmp/composer-cache \
            -e COMPOSER_CACHE_DIR=/tmp/composer-cache \
            -e APP_ENV=testing \
            -e "FLEXCRM_PROFILE=${FLEXCRM_PROFILE}" \
            -v "${COMPOSER_CACHE}:/tmp/composer-cache" \
            -v "${WORK_DIR}:/repo" \
            "${GIT_MOUNTS[@]}" \
            "${EXTRA_MOUNTS[@]}" \
            "${EXTRA_ENVS[@]}" \
            -w /repo \
            "$IMAGE" \
            "$@"
          ;;
        *)
          echo "ERROR: unknown flexcrm suite: $SUITE" >&2
          exit 2
          ;;
      esac
    fi
    ;;
  *)
    echo "ERROR: unsupported repo '$REPO' (expected flexcms or flexcrm)" >&2
    exit 2
    ;;
esac
