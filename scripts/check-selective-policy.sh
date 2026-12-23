#!/usr/bin/env bash
set -euo pipefail

: "${GITHUB_TOKEN:?set GITHUB_TOKEN (e.g. GITHUB_TOKEN=\$(gh auth token))}"

repo=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
cd "$work"

export COMPOSER_HOME="$work/composer-home"
export COMPOSER_CACHE_DIR="$work/composer-cache"
export COMPOSER_AUTH
COMPOSER_AUTH=$(php -r 'echo json_encode(["github-oauth" => ["github.com" => getenv("GITHUB_TOKEN")]], JSON_THROW_ON_ERROR);')

composer init --name=local/selective-policy --no-interaction --quiet
composer config repositories.plugin path "$repo"
composer config allow-plugins.k2gl/composer-attest true
composer config extra.k2gl-attest.mode off
composer require --dev 'k2gl/composer-attest:*@dev' --no-interaction --no-progress --prefer-dist
composer config extra.k2gl-attest.mode enforce
composer config --json extra.k2gl-attest.require-release-provenance-for '{"k2gl/enum":"k2gl/enum/.github/workflows/attest.yml"}'

# One attested fixture and an ordinary dependency without an attestation.
composer require --dev 'k2gl/enum:2.4.1' 'psr/log:3.0.2' --no-interaction --no-progress --prefer-dist --no-ansi -v \
    2>&1 | tee mixed.log
grep -F 'attestation verified for k2gl/enum (' mixed.log
grep -F 'no attestation for psr/log' mixed.log
composer attest --no-ansi 2>&1 | tee audit.log
grep -F 'psr/log — no attestation' audit.log

expect_failure() {
    local expected=$1
    shift
    if "$@" > failure.log 2>&1; then
        cat failure.log >&2
        return 1
    fi
    if ! grep -F "$expected" failure.log; then
        cat failure.log >&2
        return 1
    fi
}

# A valid signature from the wrong configured workflow must fail both entry points.
composer config --json extra.k2gl-attest.require-release-provenance-for '{"k2gl/enum":"k2gl/enum/.github/workflows/unknown.yml"}'
expect_failure 'Certificate identity does not match the expected SAN pattern' composer attest --no-ansi
expect_failure 'attestation for k2gl/enum did not verify: Certificate identity' composer reinstall k2gl/enum --prefer-dist --no-interaction --no-progress --no-ansi
composer config --unset extra.k2gl-attest.require-release-provenance-for

# The same missing archive attestation is a failure when named, even from cache.
composer config --json extra.k2gl-attest.require-attestation-for '["psr/log"]'
expect_failure 'psr/log — no build-provenance attestation' composer attest --no-ansi
if composer config source-fallback >/dev/null 2>&1; then
    composer config source-fallback true
fi
expect_failure 'psr/log has no build-provenance attestation' composer reinstall psr/log --prefer-dist --no-interaction --no-progress --no-ansi -vvv
grep -F 'Loading psr/log (3.0.2) from cache' failure.log
if grep -Fq 'Now trying to download from source' failure.log; then
    cat failure.log >&2
    exit 1
fi

composer config extra.k2gl-attest.mode warn
composer install --no-interaction --no-progress --prefer-dist --no-ansi 2>&1 | tee warn.log
grep -F 'psr/log has no build-provenance attestation' warn.log
composer attest --no-ansi 2>&1 | tee warn-audit.log
grep -F 'psr/log — no build-provenance attestation' warn-audit.log
composer config extra.k2gl-attest.mode off
composer attest --no-ansi | grep -F 'k2gl-attest is off'

# Path packages never supply a downloadable GitHub archive.
mkdir fixture
printf '%s\n' '{"name":"local/unavailable","version":"1.0.0"}' > fixture/composer.json
composer config repositories.fixture path "$work/fixture"
composer config --json extra.k2gl-attest.require-attestation-for '["local/unavailable"]'
composer config extra.k2gl-attest.mode enforce
expect_failure 'verification could not run for local/unavailable: no verifiable GitHub dist' composer require 'local/unavailable:1.0.0' --no-scripts --no-interaction --no-progress --no-ansi
composer config extra.k2gl-attest.mode warn
composer require 'local/unavailable:1.0.0' --no-interaction --no-progress --no-ansi 2>&1 | tee path.log
grep -F 'verification could not run for local/unavailable: no verifiable GitHub dist' path.log
composer config extra.k2gl-attest.mode enforce
expect_failure 'local/unavailable — verification could not run: no verifiable GitHub dist' composer attest --no-ansi

# Source installations of named packages are rejected by both entry points.
composer config --json extra.k2gl-attest.require-attestation-for '["psr/log"]'
expect_failure 'verification could not run for psr/log: installation from source' composer reinstall psr/log --prefer-source --no-interaction --no-progress --no-ansi
composer config extra.k2gl-attest.mode warn
composer install --prefer-source --no-interaction --no-progress --no-ansi 2>&1 | tee source.log
grep -F 'verification could not run for psr/log: installation from source' source.log
composer config extra.k2gl-attest.mode enforce
expect_failure 'psr/log — verification could not run: installed from source' composer attest --no-ansi
