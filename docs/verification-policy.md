# Applying a Composer attestation policy

Decide whether missing attestations are acceptable for the dependencies in your
project. When introducing verification, the `warn` mode helps discover which
packages publish usable attestations. Once the required packages consistently
verify, use an enforcement policy in the root `composer.json`:

```json
{
  "extra": {
    "k2gl-attest": {
      "mode": "enforce",
      "require-attestation-for": ["k2gl/dsse"]
    }
  }
}
```

Allow the plugin in Composer's `allow-plugins` configuration and keep plugins
enabled in the dependency installation job. An invalid or missing attestation
then fails verification for `k2gl/dsse` under this policy. For other packages,
missing attestations are allowed, while invalid attestations still fail. The
list accepts exact lowercase Composer package names. Set `require-attestation`
to `true` to require attestations for every verifiable GitHub dist as well.
Explicitly named packages without a verifiable dist are verification failures.

After installing dependencies, run `composer attest` to check already installed
GitHub-hosted packages, including packages that were present before enabling the
plugin or downloaded before its activation. Use `--prefer-dist` for installation.
Keep the Composer exit status as part of the CI gate. The command verifies the
archives again and reports selected dependencies installed from source. It does
not hash the extracted files in `vendor/`.

When publishing your own package, attest the exact GitHub dist archive that
Composer obtains for the commit recorded in its package metadata. The
[composer-attest-action](https://github.com/k2gl/composer-attest-action) publishes
both dist and release-tarball provenance.
