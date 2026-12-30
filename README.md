# composer-attest

A Composer plugin that verifies **GitHub build-provenance attestations** for the
packages you install. As Composer downloads each package, the plugin hashes the
artifact, asks GitHub for any attestation bound to that digest, and verifies the
Sigstore bundle — requiring the signing identity to be a GitHub Actions workflow
of the package's own repository.

It builds on [`k2gl/sigstore-verify`](https://github.com/k2gl/sigstore-verify) for
the cryptographic verification (certificate chain, transparency-log inclusion,
DSSE envelope, identity), so a passing check means the artifact really was built
by the repository's own CI and recorded in the public transparency log.

## Install

```bash
composer require k2gl/composer-attest
```

Composer will ask to trust the plugin the first time (it runs during install).

### Updating an existing installation

Version 1.5.1 requires [Sigstore Verify 1.7.1](https://github.com/k2gl/sigstore-verify/releases/tag/1.7.1)
or later. To refresh an existing lock file, run:

```bash
composer update k2gl/composer-attest k2gl/sigstore-verify k2gl/tuf --with-dependencies
composer show k2gl/tuf
```

Check for [TUF 1.3.0](https://github.com/k2gl/tuf/releases/tag/1.3.0) or later.
The client now checks the expiry of each targets role and keeps version history
across refreshes on a single updater. Each Composer process starts with a fresh
updater. These checks apply when resolving Sigstore's trusted root online.

## Configure

All configuration lives under `extra.k2gl-attest` in your root `composer.json`:

```json
{
  "extra": {
    "k2gl-attest": {
      "mode": "warn",
      "require-attestation": false,
      "require-attestation-for": ["k2gl/dsse"],
      "require-release-provenance-for": {
        "k2gl/enum": "k2gl/enum/.github/workflows/attest.yml"
      },
      "issuer": "https://token.actions.githubusercontent.com"
    }
  }
}
```

- **`mode`**
  - `warn` (default) — verify and print the result; a bad attestation is a
    warning, not a stop.
  - `enforce` — fail the install if an attestation is present but does not verify
    (or if a required attestation is missing).
  - `off` — do nothing.
- **`require-attestation`** — treat a package that publishes *no* attestation as a
  failure for every verifiable GitHub dist (respecting `mode`). Off by default.
- **`require-attestation-for`** — require attestations for a list of exact,
  lowercase Composer package names. Defaults to `[]`. Other packages can have
  no attestation, but an invalid attestation still fails verification. Global
  `require-attestation: true` also requires attestations for all verifiable
  packages. A named dependency without a verifiable GitHub dist fails even
  when the global option is false. Invalid lists are configuration errors.
- **`require-release-provenance-for`** — map exact Composer package names to
  trusted GitHub workflow paths, including the repository (for example,
  `k2gl/enum/.github/workflows/attest.yml`). Each named package must have a
  build-provenance attestation from that workflow, with a Fulcio source
  repository and commit digest matching the trusted repository and Composer
  reference. Source and dist references must agree when both are present,
  and the expected revision must be a full Git commit SHA. The configured
  workflow must belong to the package's GitHub repository. This also implies
  `require-attestation-for` for that package. Defaults to an empty map.
- **`issuer`** — the OIDC issuer the signing certificate must carry. Defaults to
  GitHub Actions.
- **`emit-vsa`** — after a package verifies, write a SLSA Verification Summary
  Attestation recording the outcome (see [below](#emit-a-verification-summary-vsa)).
  Off by default.
- **`vsa-dir`** — where those VSA files are written. Defaults to `.attestations/vsa`.

## What you'll see

```
  ✓ attestation verified for k2gl/sigstore-verify (k2gl/sigstore-verify)
  · no attestation for some/other-package
```

The lookup requests build-provenance attestations, and verification checks the
authenticated in-toto predicate type (SLSA provenance v1 or v0.2) and the artifact
digest. Other attestation types do not satisfy a build-provenance requirement.

Under `enforce`, a package whose attestation fails verification aborts the install
with a non-zero exit code.
If verification cannot run, `warn` reports a warning and `enforce` stops the
operation with the verification error. HTTP 403/429, network failures and malformed
responses are verification errors. GitHub returns HTTP 404 for a digest with no
attestations and may also use it for inaccessible repositories. Ensure that your
credentials grant access to the repository and its attestations. An empty list
or HTTP 404 is subject to the `require-attestation` policy. This can happen during a reinstall of TUF,
which supplies the trusted root loader.

## Verify on demand

The plugin verifies dist archives during download, including archives loaded
from Composer's cache, while the plugin is active. A new installation of the
plugin may miss downloads before activation. Explicitly named dependencies
need a verifiable dist; normal install/update operations also reject source
checkouts in enforce mode. Composer's `--no-scripts` disables the package-event
check for source installs, and `--no-plugins` disables the plugin entirely.
Use `--prefer-dist` and run the following command after installation, including
when the dependencies were already installed:

```bash
composer attest
```

It re-fetches each installed GitHub-hosted package's dist, verifies its
attestation, and prints a summary — honouring the same `extra.k2gl-attest` policy,
and exiting non-zero on a failure under `enforce`. It reports explicitly named
packages installed from source or without a verifiable dist as failures. The
command checks the published archives; it cannot detect modifications to the
extracted files in `vendor/`.

## Emit a Verification Summary (VSA)

The check itself is transient — a line in the install log that scrolls past. Turn
on `emit-vsa` to also record each passing verification as a **SLSA Verification
Summary Attestation** (`https://slsa.dev/verification_summary/v1`): a portable
in-toto Statement you can store next to `vendor/`, hand to a downstream policy
gate, or sign later.

```json
{
  "extra": {
    "k2gl-attest": { "mode": "warn", "emit-vsa": true }
  }
}
```

For each verified package the plugin writes `<vsa-dir>/<vendor>-<name>-<version>.vsa.json`
— a Statement over the artifact digest carrying the verifier, the policy issuer it
required, the outcome (`PASSED`), and the SLSA level GitHub build provenance meets
(`SLSA_BUILD_LEVEL_2`). `composer attest` emits them for the whole `vendor/` in one
pass. Built on [`k2gl/slsa-provenance`](https://github.com/k2gl/slsa-provenance).

### Sign them

Point `vsa-sign-key` at a PEM private key and each VSA is signed into a DSSE
envelope (`<vendor>-<name>-<version>.vsa.dsse.json`) instead of a bare statement —
a verifiable attestation you can hand to anyone holding the public key:

```json
{
  "extra": {
    "k2gl-attest": { "emit-vsa": true, "vsa-sign-key": "keys/vsa-signing.pem" }
  }
}
```

The algorithm is read from the key — RSA or ECDSA P-256/384/521. Signing is with a
local key: a Composer install has no interactive OIDC flow, so keyless (Fulcio)
signing is out of scope here. A bad or unreadable key is reported and skipped, never
aborting the install.

## How it works

The plugin subscribes to Composer's `POST_FILE_DOWNLOAD` event. For each package
dist it:

1. computes the artifact's SHA-256 digest;
2. requests `GET /repos/{owner}/{repo}/attestations/sha256:{digest}` (through
   Composer's authenticated HTTP client);
3. parses each returned Sigstore bundle and verifies it with `sigstore-verify`,
   requiring a GitHub Actions identity of `{owner}/{repo}`;
4. confirms the artifact's digest is one of the in-toto statement's subjects.

## Cross-checked against GitHub's own tooling

Two independent implementations agreeing is stronger evidence than either one's
own tests. The [cross-check workflow](.github/workflows/cross-check.yml) verifies a
real attested package with **both** this verifier (pure PHP) and GitHub's official
`gh attestation verify` (sigstore-go), and requires them to agree — verified on the
clean zipball, rejected on a tampered one. Run it yourself:

```bash
GITHUB_TOKEN=$(gh auth token) bash scripts/cross-check.sh
```

## Which archive to attest

For a GitHub-hosted package, Composer downloads the dist as a **GitHub ZIP archive**
(`api.github.com/repos/{owner}/{repo}/zipball/{ref}`). For the plugin to verify a
package at install time, the repository must publish a build-provenance
attestation **for that ZIP archive's digest**. A release tarball attestation covers
the tarball downloaded from GitHub Releases.

[`k2gl/composer-attest-action`](https://github.com/k2gl/composer-attest-action)
attests both archives. The [parallel install check](scripts/check-parallel-install.sh)
verifies the published Fluent Assertions ZIP with the plugin active in `enforce`
mode.

## Requirements

- PHP 8.1+
- Composer 2 (`composer-plugin-api ^2.0`)

## Further reading

- [Applying a Composer attestation policy](docs/verification-policy.md)

## License

MIT
