<?php

declare(strict_types=1);

namespace K2gl\ComposerAttest;

use Closure;
use JsonException;
use K2gl\InToto\Exception\InTotoException;
use K2gl\InToto\Statement;
use K2gl\Sigstore\Bundle;
use K2gl\Sigstore\Exception\SigstoreException;
use K2gl\Sigstore\IdentityPolicy;
use K2gl\Sigstore\SigstoreVerifier;
use K2gl\Sigstore\SubjectPolicy;
use K2gl\Sigstore\TrustedRoot;
use K2gl\Slsa\Provenance;
use K2gl\Slsa\V02\Provenance as ProvenanceV02;
use stdClass;
use Throwable;

/**
 * Checks a downloaded package against GitHub's build-provenance attestations:
 * it hashes the artifact, asks GitHub for any attestation bound to that digest,
 * and verifies the Sigstore bundle with {@see SigstoreVerifier}, requiring the
 * signing identity to be a GitHub Actions workflow of the package's own repo.
 *
 * The HTTP fetch is injected (a closure returning the response body or null for
 * "not found"), so the plugin can hand it Composer's authenticated downloader
 * and tests can hand it a canned response.
 */
final class AttestationVerifier
{
    /** @param Closure(string): ?string $fetch (url) => JSON body, or null when absent (404) */
    public function __construct(
        private readonly Closure $fetch,
        private readonly TrustedRoot $trustedRoot,
        private readonly Policy $policy,
    ) {}

    public function verify(
        string $owner,
        string $repo,
        string $artifactPath,
        ?string $packageName = null,
        ?string $sourceReference = null,
    ): VerificationResult {
        if ($packageName === null && $this->policy->requireReleaseProvenanceFor !== []) {
            return VerificationResult::failed('package name is required for release provenance policy');
        }

        $repository = $owner . '/' . $repo;
        $workflow = $packageName === null ? null : ($this->policy->requireReleaseProvenanceFor[$packageName] ?? null);
        $identityPolicy = IdentityPolicy::sanRegex(
            sprintf('#^https://github\.com/%s/#', preg_quote($repository, '#')),
            $this->policy->issuer,
        );

        if ($workflow !== null) {
            if (! str_starts_with($workflow, $repository . '/.github/workflows/')) {
                return VerificationResult::failed('package repository does not match the trusted release workflow');
            }

            if ($sourceReference === null || preg_match('/^[0-9a-f]{40}$/iD', $sourceReference) !== 1) {
                return VerificationResult::failed('release provenance requires a full, consistent Composer source reference');
            }

            $identityPolicy = IdentityPolicy::sanRegex(
                '#^https://github\.com/' . preg_quote($workflow, '#') . '@.+$#D',
                $this->policy->issuer,
            )->withSource(
                repository: 'https://github.com/' . $repository,
                digest: strtolower($sourceReference),
            );
        }

        $digest = @hash_file('sha256', $artifactPath);

        if ($digest === false) {
            return VerificationResult::failed('could not read the downloaded artifact');
        }
        try {
            $body = ($this->fetch)(sprintf('https://api.github.com/repos/%s/%s/attestations/sha256:%s?predicate_type=provenance', $owner, $repo, $digest));
        } catch (Throwable $e) {
            return VerificationResult::failed('could not fetch attestations: ' . $e->getMessage());
        }

        if ($body === null) {
            return VerificationResult::noAttestation();
        }

        try {
            $data = json_decode($body, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return VerificationResult::failed('invalid JSON in attestation response');
        }

        if (! $data instanceof stdClass || ! is_array($data->attestations ?? null)) {
            return VerificationResult::failed('malformed attestation response');
        }

        if ($data->attestations === []) {
            return VerificationResult::noAttestation();
        }

        $bundles = $this->bundles($data->attestations);

        if ($bundles === []) {
            return VerificationResult::failed('no parseable bundles in attestation response');
        }
        $verifier = new SigstoreVerifier;
        $lastError = 'attestation did not verify';

        // GitHub build-provenance attestations are DSSE in-toto statements: verify
        // the envelope, then confirm the artifact digest is one of its subjects.
        foreach ($bundles as $bundle) {
            try {
                if ($bundle->dsseEnvelope === null) {
                    $lastError = 'attestation does not contain an in-toto statement';

                    continue;
                }

                $statement = Statement::fromEnvelope($bundle->dsseEnvelope);

                if (! in_array($statement->predicateType, [Provenance::PREDICATE_TYPE, ProvenanceV02::PREDICATE_TYPE], true)) {
                    $lastError = 'attestation is not SLSA build provenance';

                    continue;
                }

                $verifier->verify(
                    bundle: $bundle,
                    trustedRoot: $this->trustedRoot,
                    identityPolicy: $identityPolicy,
                );
                (new SubjectPolicy('sha256', $digest))->verify($statement);

                return VerificationResult::verified($repository, $digest);
            } catch (SigstoreException|InTotoException $e) {
                $lastError = $e->getMessage();
            }
        }

        return VerificationResult::failed($lastError);
    }

    /**
     * @param array<array-key, mixed> $attestations
     * @return list<Bundle>
     */
    private function bundles(array $attestations): array
    {
        $bundles = [];

        foreach ($attestations as $attestation) {
            $bundle = $attestation instanceof stdClass ? ($attestation->bundle ?? null) : null;

            if (! $bundle instanceof stdClass) {
                continue;
            }

            try {
                $bundles[] = Bundle::fromJson(json_encode($bundle, JSON_THROW_ON_ERROR));
            } catch (SigstoreException|JsonException) {
                // Skip an unparseable bundle; another attestation may still verify.
            }
        }

        return $bundles;
    }
}
