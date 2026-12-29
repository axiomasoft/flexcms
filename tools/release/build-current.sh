#!/bin/bash
# Execute under the shared stand lock. All paths must be absolute. No checkout or network in the target.
set -euo pipefail
profile=${1:?cms or store}
vendor=${2:?read-only test vendor}
dist=${3:?approved dist}
theme=${4:?Themeply distribution}
output=${5:?new release directory}
case "$profile" in cms|store) ;; *) exit 2;; esac
for path in "$vendor" "$dist" "$theme" "$output"; do [[ $path = /* ]]; done
[[ ! -e $output && ! -L $output ]]
sha=$(git rev-parse HEAD)
release_id=b1
case "${6:-}" in
    --previous) sha=$(git rev-parse HEAD^); release_id=b0 ;;
    '') ;;
    *) exit 2 ;;
esac
[[ $(git rev-parse --show-toplevel) = "$PWD" && -z $(git status --porcelain) ]]
[[ "$(realpath -m "$output")/" != "$PWD/"* ]]
work=$(mktemp -d "$(dirname "$output")/.current.XXXXXXXX")
name=flexcms-build-${work##*.}
cleanup() {
    docker rm -f "$name" >/dev/null 2>&1 || true
    rm -rf -- "$work"
}
trap cleanup EXIT
trap 'exit 130' INT TERM
mkdir "$work/source" "$work/root"
git archive "$sha" app bootstrapper packages editions config/platform themes tools/release tests/Support/Publisher/PublisherKeyring.php |
    tar -xf - -C "$work/source"
cd "$work/source"
php_image=${FLEXCMS_PHP_IMAGE:-flexcms-t01:p1}
run=(docker run --rm --name "$name" --network none --user "$(id -u):$(id -g)"
    -v "$PWD:/repo:ro" -v "$work/root:/build" -w /build
    -e PROFILE="$profile" -e RELEASE_ID="$release_id" -e APP_ENV=testing -e DB_CONNECTION=pgsql -e CACHE_STORE=array -e SESSION_DRIVER=array)
"${run[@]}" -v "$vendor:/input:ro" -v "$dist:/dist:ro" -v "$theme:/theme:ro" \
    -e COMPOSER_DISABLE_NETWORK=1 -e COMPOSER_HOME=/tmp/composer -e COMPOSER_MEMORY_LIMIT=512M "$php_image" sh -ec '
    php_cli() { php -d memory_limit=512M -d display_errors=stderr "$@"; }
    php_cli /repo/tools/release/preflight.php >/dev/null
    cp /repo/editions/"$PROFILE"/composer.* .
    cp -R /input vendor
    php_cli /usr/local/bin/composer install --no-dev --no-plugins --no-scripts --no-progress --no-interaction --quiet
    php_cli /usr/local/bin/composer check-platform-reqs --no-dev --quiet
    mkdir reports
    plan=$(php_cli /repo/tools/release/prepare.php "$PROFILE" --current /theme "$RELEASE_ID")
    export PROFILE_PLAN_SHA256="$plan"
    php_cli artisan modules:compile
    php_cli /repo/tools/release/probe.php >reports/cold.json
    for connection in control pgsql; do
        php_cli artisan flexcms:schema --mode=plan --connection="$connection" --database="test_$connection" --release="$RELEASE_ID" --json >"reports/$connection.json" ||
            { head -c 1000 "reports/$connection.json"; exit 1; }
    done
    php_cli artisan config:cache
    php_cli /repo/tools/release/probe.php >reports/warm.json
    php_cli /repo/tools/release/verify.php
    '
python3 tools/release/artifact.py "$work/root" "$theme" "$work/out"
release=("$work/out/$profile"/*)
[[ ${#release[@]} = 1 && -f $release/application.zip ]]
plan=$(sha256sum "$work/root/bootstrap/plan.json" | cut -d' ' -f1)
"${run[@]}" -v "$release:/output" -e PROFILE_PLAN_SHA256="$plan" "$php_image" \
    php -d memory_limit=512M -d display_errors=stderr /repo/tools/release/sign-test.php /output "$sha"
cp "$work/root/reports/"{control,pgsql}.json "$release/"
mv -Tn "$release" "$output"
[[ ! -e $release ]]
