#!/usr/bin/env bash
set -euo pipefail

: "${GITHUB_TOKEN:?set GITHUB_TOKEN (e.g. GITHUB_TOKEN=\$(gh auth token))}"

repo=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
cd "$work"

export COMPOSER_HOME="$work/composer-home"
export COMPOSER_CACHE_DIR="$work/composer-cache"
export COMPOSER_MAX_PARALLEL_HTTP=12
export COMPOSER_AUTH
COMPOSER_AUTH=$(php -r 'echo json_encode(["github-oauth" => ["github.com" => getenv("GITHUB_TOKEN")]], JSON_THROW_ON_ERROR);')

composer init --name=local/attested-install --no-interaction --quiet
composer config repositories.plugin path "$repo"
composer config allow-plugins.k2gl/composer-attest true
composer config extra.k2gl-attest.mode enforce

# Activate the plugin before Composer downloads the fixture and its dependencies.
composer require --dev 'k2gl/composer-attest:*@dev' --no-scripts --no-interaction --no-progress
composer require --dev 'k2gl/phpunit-fluent-assertions:13.0.0' --prefer-dist --no-scripts --no-interaction --no-progress --no-ansi \
    2>&1 | tee install.log

test "$(grep -c 'Downloading ' install.log)" -gt 1
grep -F 'attestation verified for k2gl/phpunit-fluent-assertions (' install.log

# Reinstall removes TUF before the plugin can construct its trusted root.
composer config extra.k2gl-attest.mode warn
COMPOSER_CACHE_DIR="$work/warn-cache" composer reinstall k2gl/tuf --no-interaction --no-progress --no-ansi \
    2>&1 | tee warn.log
grep -Fq 'attestation for k2gl/tuf did not verify: verification could not run:' warn.log
test -f vendor/k2gl/tuf/src/Updater.php

composer config extra.k2gl-attest.mode enforce
if COMPOSER_CACHE_DIR="$work/enforce-cache" composer reinstall k2gl/tuf --no-interaction --no-progress --no-ansi \
    > enforce.log 2>&1; then
    cat enforce.log >&2
    exit 1
fi
if ! grep -Fq 'attestation for k2gl/tuf did not verify: verification could not run:' enforce.log; then
    cat enforce.log >&2
    exit 1
fi
