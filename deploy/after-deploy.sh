#!/usr/bin/env bash
#
# Runs on the server after every deploy, from the panel's folder (DEPLOY_PATH),
# once the new code, PHP dependencies and built pages are in place.
#
# The pages (npm ci && npm run build) are built on GitHub's runner before this,
# and the result is uploaded to public/build, so there is no build to run here.
#
# Add the commands you want to run after each deploy here. Use "$PHP" for php
# and "$COMPOSER" for composer: they are the PHP_BIN / COMPOSER_BIN Actions
# variables, or plain php / composer.
#
# A command that fails stops the script and marks the deploy as failed. End a
# command with `|| true` if a failure should not do that.

set -euo pipefail

PHP="${PHP:-php}"
COMPOSER="${COMPOSER:-composer}"

"$PHP" artisan migrate --force
"$PHP" artisan optimize:clear

# Queue workers keep the old code in memory until restarted. Horizon needs
# Redis, which this host may not run, so this one is allowed to fail.
"$PHP" artisan horizon:terminate || echo "Skipped horizon:terminate (Redis not reachable)"

# Add your own commands below, for example:
# "$PHP" artisan config:cache
# "$PHP" artisan route:cache
# "$PHP" artisan view:cache
