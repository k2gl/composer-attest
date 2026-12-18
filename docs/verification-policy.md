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
      "require-attestation": true
    }
  }
}
```

Allow the plugin in Composer's `allow-plugins` configuration and keep plugins
enabled in the dependency installation job. An invalid or missing attestation
then fails verification under this policy. Packages without a GitHub dist need
to be accounted for in the application's overall supply-chain policy.

After installing dependencies, run `composer attest` to check already installed
GitHub-hosted packages, including packages that were present before enabling the
plugin. Keep the Composer exit status as part of the CI gate.

When publishing your own package, attest the exact GitHub dist archive that
Composer obtains for the commit recorded in its package metadata. The
[composer-attest-action](https://github.com/k2gl/composer-attest-action) publishes
both dist and release-tarball provenance.
