#!/bin/sh
set -eu
: "${PROFILE:?}"
export DB_CONNECTION=pgsql CACHE_STORE=array SESSION_DRIVER=array
export APP_ENV=testing
mkdir -p reports
plan=$(php /repo/tools/release/prepare.php "$PROFILE")
export PROFILE_PLAN_SHA256=$plan
probe=/repo/tools/release/probe.php
rm -f bootstrap/cache/config.php
php "$probe" modules:compile
php "$probe" >reports/cold.json
php "$probe" config:cache
php "$probe" >reports/warm.json
php /repo/tools/release/verify.php
