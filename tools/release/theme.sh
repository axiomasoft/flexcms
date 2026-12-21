#!/bin/sh
set -eu
# In the pinned Node image, with the archived themeon commit as working directory.
test "$(node -v)" = v24.24.0
test "$(pnpm -v)" = 11.10.0
pnpm install --ignore-scripts --frozen-lockfile --filter @themeply/css
node packages/css/scripts/build.mjs
echo 'df5408f98f9458ff32f3aa7744876b642c17b33909ac2272d6ed7d38401af3de  packages/css/dist/reset.css' | sha256sum -c -
