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

case "$REPO" in
  flexcms)
    IMAGE="${FLEXCMS_QA_IMAGE:-flexcms-t01:p1}"
    case "$SUITE" in
      qa|pg|vendor-verify)
        exec "$WORK_DIR/scripts/run-qa.sh" "$SUITE" "$@"
        ;;
      exec)
        mkdir -p "${HOME}/.cache/composer"
        GIT_MOUNTS=()
        if [[ -f "${WORK_DIR}/.git" ]]; then
          GIT_DIR_RAW="$(sed -n 's/^gitdir:[[:space:]]*//p' "${WORK_DIR}/.git" | head -n 1)"
          if [[ -n "$GIT_DIR_RAW" ]]; then
            if [[ "$GIT_DIR_RAW" != /* ]]; then
              GIT_DIR_ABS="$(cd "${WORK_DIR}" && realpath "$GIT_DIR_RAW")"
            else
              GIT_DIR_ABS="$GIT_DIR_RAW"
            fi
            COMMON_GIT="$(git -C "${WORK_DIR}" rev-parse --git-common-dir 2>/dev/null || true)"
            if [[ -n "$COMMON_GIT" ]]; then
              if [[ "$COMMON_GIT" != /* ]]; then
                COMMON_GIT="$(cd "${WORK_DIR}" && realpath "$COMMON_GIT")"
              fi
              GIT_MOUNTS+=(-v "${COMMON_GIT}:${COMMON_GIT}:ro")
            fi
            if [[ -d "$GIT_DIR_ABS" && "$GIT_DIR_ABS" != "${COMMON_GIT:-}" ]]; then
              GIT_MOUNTS+=(-v "${GIT_DIR_ABS}:${GIT_DIR_ABS}:ro")
            fi
          fi
        fi
        exec docker run --rm \
          --user "${HOST_UID}:${HOST_GID}" \
          --network host \
          -e HOME=/tmp \
          -e COMPOSER_HOME=/tmp/composer-cache \
          -e COMPOSER_CACHE_DIR=/tmp/composer-cache \
          -e APP_ENV=testing \
          -v "${HOME}/.cache/composer:/tmp/composer-cache" \
          -v "${WORK_DIR}:/repo" \
          "${GIT_MOUNTS[@]}" \
          -w /repo \
          "$IMAGE" "$@"
        ;;
      *)
        echo "ERROR: unknown flexcms suite: $SUITE" >&2
        exit 2
        ;;
    esac
    ;;
  flexcrm)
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
    ;;
  *)
    echo "ERROR: unsupported repo '$REPO' (expected flexcms or flexcrm)" >&2
    exit 2
    ;;
esac
