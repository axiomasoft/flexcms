#!/usr/bin/env bash
# Executed inside a fresh QA container. The Unix socket is shared only with the host's probe.
set -euo pipefail
export FLEX_HTTP_PROBE=1
mkdir -m 700 /tmp/flex-probe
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
php-fpm -F -y /tmp/flex-probe/pool.conf &
pool=$!
trap 'kill "$pool" 2>/dev/null || true; cat /tmp/flex-probe/error.log >&2' EXIT
(
  while [[ ! -s /tmp/flex-probe/fixture.json || ! -S "$1/fpm.sock" ]]; do sleep 0.1; done
  if [[ "${2:-}" == browser ]]; then
    directory=$(php -r 'echo json_decode(file_get_contents("/tmp/flex-probe/fixture.json"), true, flags: JSON_THROW_ON_ERROR)["directory"];')
    mkdir -p "$1/assets/r1"
    cp "$directory"/assets/r1/*.css "$1/assets/r1/"
  fi
  touch "$1/ready"
  while [[ ! -f "$1/done" ]]; do sleep 0.1; done
  touch /tmp/flex-probe/done
) &
timeout --kill-after=5 180 vendor/bin/phpunit --filter test_publishing_page_warms tests/Feature/Core/AssembledOutboxDeliveryTest.php
