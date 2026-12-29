#!/bin/sh
# From the repository root. 100% offline build from embedded extra/ (zero network, zero CI tokens).
set -eu
work=${1:?absolute output directory}
case "$work" in /*) ;; *) exit 2;; esac
mkdir "$work"
mkdir "$work/src" "$work/theme"
python3 tools/release/dist.py "$work/src" "$work/dist"
cp -R extra/vendors/themeply/. "$work/theme/"
docker build -t flexcms-t01:p1 tools/release
for profile in cms store studio; do
    mkdir "$work/$profile"
    docker run --rm -v "$PWD:/repo:ro" -v "$work/dist:/dist:ro" -v "$work/$profile:/app" \
        -e PROFILE="$profile" -e OWNER="$(id -u):$(id -g)" -w /app flexcms-t01:p1 sh -ec '
        php /repo/tools/release/preflight.php
        cp /repo/editions/"$PROFILE"/composer.* .
        composer validate --no-plugins --no-check-publish
        composer install --prefer-dist --no-dev --no-plugins --no-scripts --no-progress --no-interaction
        composer check-platform-reqs --no-dev
        sh /repo/tools/release/boot.sh
        chown -R "$OWNER" public bootstrap/cache'
    python3 tools/release/artifact.py "$work/$profile" "$work/theme" "$work/editions"
done
