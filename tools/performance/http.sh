#!/usr/bin/env bash
# Executed inside a fresh QA container. The Unix socket is shared only with the host's probe.
set -euo pipefail
export FLEX_HTTP_PROBE=1 FLEX_HTTP_PAGES="${3:-1}"
mkdir -m 700 /tmp/flex-probe
# A regular file blocks both FileStore lookups and creation of its hashed directories.
touch /tmp/flex-probe/blocked-cache
cat >/tmp/flex-probe/pool.conf <<EOF
[global]
error_log = /tmp/flex-probe/error.log
[http]
listen = $1/fpm.sock
listen.mode = 0600
pm = static
pm.max_children = 4
pm.max_requests = 50
clear_env = no
catch_workers_output = yes
EOF
# The publisher adds Search. Do not share Laravel's provider manifest with FPM or other test runs.
APP_SERVICES_CACHE=/tmp/flex-probe/web-services.php php-fpm -F -y /tmp/flex-probe/pool.conf &
pool=$!
trap 'kill "$pool" 2>/dev/null || true; cat /tmp/flex-probe/error.log >&2' EXIT
(
  while [[ ! -s /tmp/flex-probe/fixture.json || ! -S "$1/fpm.sock" ]]; do sleep 0.1; done
  if [[ "${2:-}" == browser ]]; then
    directory=$(php -r 'echo json_decode(file_get_contents("/tmp/flex-probe/fixture.json"), true, flags: JSON_THROW_ON_ERROR)["directory"];')
    mkdir -p "$1/assets/r1"
    cp "$directory"/assets/r1/*.css "$1/assets/r1/"
  fi
  cp /tmp/flex-probe/batch.json "$1/batch.json"
  touch "$1/ready"
  while [[ ! -f "$1/done" ]]; do sleep 0.1; done
  touch /tmp/flex-probe/done
) &
# The test publisher registers Search at boot. Only FPM should reuse the deployment config cache.
APP_CONFIG_CACHE=/tmp/flex-probe/publisher-config.php APP_SERVICES_CACHE=/tmp/flex-probe/publisher-services.php timeout --kill-after=5 180 vendor/bin/phpunit --filter test_publishing_page_warms tests/Feature/Core/AssembledOutboxDeliveryTest.php
