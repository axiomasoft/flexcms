#!/bin/sh
set -eu
cp /repo/tools/release/phpunit.xml .
mkdir -p reports
export PROFILE_PLAN_SHA256=$(sha256sum bootstrap/plan.json | cut -d' ' -f1)
echo "PROFILE=$PROFILE"
echo 'vendor/bin/phpunit --filter ProfileCompositionTest'
vendor/bin/phpunit --filter ProfileCompositionTest
