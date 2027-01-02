#!/usr/bin/env bash
# Host side. Only Chromium and nginx run here. All database work stays inside QA.
set -euo pipefail
pages=${1:-1}
cache=${2:-uncached}
[[ $# -le 2 && $pages =~ ^(1|50|150)$ ]] || exit 2
if [[ $cache =~ ^(--dam|--dam-upload)$ ]]; then
    [[ $pages == 1 ]] || exit 2
elif [[ ! $cache =~ ^(uncached|--cached)$ ]]; then
    exit 2
fi
mkdir -p build
directory=$(mktemp -d build/editor-XXXXXXXX)
tools=tools/performance/editor
cleanup() {
    touch "$directory/done"
    if [[ -v fixture ]]; then wait "$fixture" || true; fi
    if [[ -v nginx ]]; then
        kill "$nginx" 2>/dev/null || true
        wait "$nginx" || true
    fi
    rm -rf "$directory"
}
trap cleanup EXIT
config="$PWD/$tools/nginx.conf"
(cd "$directory" && exec nginx -p "$PWD" -c "$config" -e stderr) &
nginx=$!
scripts/run-qa.sh exec bash "$tools/pool.sh" "/repo/$directory" "$pages" "$cache" >&2 &
fixture=$!
until [[ -f $directory/ready && -S $directory/fpm.sock && -S $directory/http.sock ]]; do
    kill -0 "$fixture"
    kill -0 "$nginx"
    ((SECONDS < 120)) || exit 1
    sleep .1
done
timeout 90 node "$tools/browser.cjs" "$directory" "$pages" "$(git rev-parse HEAD)" "$cache" >"$directory/report"
touch "$directory/done"
wait "$fixture"
unset fixture
cat "$directory/report"
