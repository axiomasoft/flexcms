#!/bin/sh
# From the repository root. 100% offline deterministic build of all 4 editions (zero network, zero nested docker).
set -eu
work=${1:?absolute output directory}
case "$work" in /*) ;; *) exit 2;; esac
php tools/release/build-editions.php "$work"
