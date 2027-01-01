#!/usr/bin/env bash
# Container side. Keep session, fixture and application key outside the mount.
set -euo pipefail
export FLEX_EDITOR_DIR=$1 FLEX_EDITOR_PAGES=$2 FLEX_EDITOR_MODE=$3
mkdir -m 700 /tmp/editor /tmp/editor/sessions
cat >/tmp/editor/pool.conf <<POOL
[global]
error_log = /tmp/editor/error.log
[editor]
listen = $1/fpm.sock
listen.mode = 0600
pm = static
pm.max_children = 2
clear_env = no
catch_workers_output = yes
POOL
# Use a private cache and one ephemeral installation key across FPM and route:cache.
export APP_ROUTES_CACHE=/tmp/editor/routes.php APP_CONFIG_CACHE=/tmp/editor/config.php
APP_KEY=$(php -r 'echo "base64:".base64_encode(random_bytes(32));')
export APP_KEY
if [[ $3 == --cached ]]; then php artisan route:cache; fi
php-fpm -F -y /tmp/editor/pool.conf &
pool=$!
trap 'kill "$pool" 2>/dev/null || true' EXIT
APP_ROUTES_CACHE=/tmp/editor/cli-routes.php timeout 210 vendor/bin/phpunit --do-not-cache-result tools/performance/editor/EditorFixtureTest.php
