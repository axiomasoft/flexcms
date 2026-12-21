#!/bin/sh
# From the repository root. All outputs live in a new directory outside git.
set -eu
work=${1:?absolute output directory}
case "$work" in /*) ;; *) exit 2;; esac
mkdir "$work"
mkdir "$work/src" "$work/theme"
python3 tools/release/dist.py "$work/src" "$work/dist"
ref=$(python3 -c 'import json; print(json.load(open("profiles/workspace.json"))["themeon"]["commit"])')
git -C "$work/src/themeon" archive "$ref" | tar -xf - -C "$work/theme"
docker build -t flexcms-t01:p1 tools/release
docker run --rm -v "$PWD:/repo:ro" -v "$work/theme:/theme" -w /theme \
    node:24-trixie-slim@sha256:dba4ec110a0d6a2f5c030319586a231e634325e344b80577e25f9cbf303aa6f7 \
    sh -ec 'npm install --global pnpm@11.10.0 && sh /repo/tools/release/theme.sh'
for profile in cms store studio; do
    mkdir "$work/$profile"
    docker run --rm -v "$PWD:/repo:ro" -v "$work/dist:/dist:ro" -v "$work/$profile:/app" \
        -e PROFILE="$profile" -e OWNER="$(id -u):$(id -g)" -w /app flexcms-t01:p1 sh -ec '
        php /repo/tools/release/preflight.php
        cp /repo/profiles/"$PROFILE"/composer.* .
        composer validate --no-plugins --no-check-publish
        composer install --prefer-dist --no-dev --no-plugins --no-scripts --no-progress --no-interaction
        composer check-platform-reqs --no-dev
        sh /repo/tools/release/boot.sh
        chown "$OWNER" public'
    python3 tools/release/artifact.py "$work/$profile" "$work/theme" "$work/profiles"
done
