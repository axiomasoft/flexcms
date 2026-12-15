#!/bin/sh
# A separate test installation preserves the --no-dev tree.
set -eu
work=${1:?absolute build directory}
for profile in cms store studio; do
    mkdir "$work/test-$profile"
    docker run --rm -v "$PWD:/repo:ro" -v "$work/dist:/dist:ro" -v "$work/test-$profile:/app" \
        -e PROFILE="$profile" -w /app flexcms-t01:p1 sh -ec '
        php /repo/tools/release/preflight.php
        cp /repo/profiles/"$PROFILE"/composer.* .
        composer install --prefer-dist --no-plugins --no-scripts --no-progress --no-interaction
        sh /repo/tools/release/boot.sh
        sh /repo/tools/release/test.sh'
done
