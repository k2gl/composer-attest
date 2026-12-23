<?php

declare(strict_types=1);

namespace K2gl\ComposerAttest\Tests;

use K2gl\ComposerAttest\AttestationVerifier;
use K2gl\ComposerAttest\Policy;
use K2gl\ComposerAttest\VerificationResult;
use K2gl\Sigstore\TrustedRoot;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Closure;
use RuntimeException;
use PHPUnit\Framework\Attributes\DataProvider;

use function K2gl\PHPUnitFluentAssertions\fact;

#[CoversClass(AttestationVerifier::class)]
#[CoversClass(VerificationResult::class)]
final class AttestationVerifierTest extends TestCase
{
    private string $artifact;

    protected function setUp(): void
    {
        $this->artifact = tempnam(sys_get_temp_dir(), 'attest');
        file_put_contents($this->artifact, 'some package bytes');
    }

    protected function tearDown(): void
    {
        @unlink($this->artifact);
    }

    public function testNoAttestationWhenGithubReturns404(): void
    {
        $result = $this->verifier(fn (): ?string => null)->verify('k2gl', 'dsse', $this->artifact);

        fact($result->hasAttestation())->false();
        fact($result->isFailure())->false();
    }

    public function testNoAttestationWhenListIsEmpty(): void
    {
        $result = $this->verifier(fn (): string => '{"attestations": []}')->verify('k2gl', 'dsse', $this->artifact);

        fact($result->hasAttestation())->false();
    }

    public function testMalformedBundlesFailWhenNoneCanBeParsed(): void
    {
        $result = $this->verifier(fn (): string => '{"attestations": [{"bundle": {"nonsense": true}}]}')
            ->verify('k2gl', 'dsse', $this->artifact);

        fact($result->isFailure())->true();
    }

    public function testFetchFailureIsReported(): void
    {
        $result = $this->verifier(fn () => throw new RuntimeException('request timed out'))
            ->verify('k2gl', 'dsse', $this->artifact);

        fact($result->isFailure())->true();
        fact($result->message)->containsString('request timed out');
    }

    #[DataProvider('malformedResponses')]
    public function testMalformedResponseFails(string $body): void
    {
        $result = $this->verifier(fn (): string => $body)->verify('k2gl', 'dsse', $this->artifact);

        fact($result->isFailure())->true();
    }

    public static function malformedResponses(): iterable
    {
        yield 'invalid JSON' => ['{'];
        yield 'missing list' => ['{}'];
        yield 'null list' => ['{"attestations":null}'];
        yield 'object instead of list' => ['{"attestations":{}}'];
        yield 'invalid list member' => ['{"attestations":[null]}'];
    }

    public function testUnreadableArtifactFails(): void
    {
        $result = $this->verifier(fn (): ?string => null)->verify('k2gl', 'dsse', '/no/such/file');

        fact($result->isFailure())->true();
    }

    public function testRealBundleVerifiesButDoesNotCoverAnUnrelatedArtifact(): void
    {
        // A genuine GitHub provenance bundle for sigstore/sigstore-js. The Sigstore
        // verification (identity + transparency) passes, but our throwaway artifact
        // is not among its subjects — so the result is a covered-artifact failure,
        // exercising the full verify path without needing the original artifact.
        $body = json_encode(['attestations' => [['bundle' => json_decode($this->fixture('bundle-provenance.json'), true)]]]);

        $result = $this->verifier(fn (): string => (string) $body)->verify('sigstore', 'sigstore-js', $this->artifact);

        fact($result->hasAttestation())->true();
        fact($result->isVerified())->false();
        fact($result->isFailure())->true();
    }

    public function testWrongRepoIdentityIsRejected(): void
    {
        $body = json_encode(['attestations' => [['bundle' => json_decode($this->fixture('bundle-provenance.json'), true)]]]);

        // Same bundle, but claimed for a repo whose identity the cert does not carry.
        $result = $this->verifier(fn (): string => (string) $body)->verify('attacker', 'sigstore-js', $this->artifact);

        fact($result->isVerified())->false();
        fact($result->isFailure())->true();
    }

    public function testRejectsRepositoryAndReferenceMismatchBeforeFetching(): void
    {
        // arrange
        $policy = new Policy(requireReleaseProvenanceFor: ['k2gl/dsse' => 'k2gl/dsse/.github/workflows/attest.yml']);
        $verifier = $this->verifier(fn () => throw new RuntimeException('unexpected network request'), $policy);

        // act
        $repositoryMismatch = $verifier->verify(
            owner: 'other',
            repo: 'dsse',
            artifactPath: $this->artifact,
            packageName: 'k2gl/dsse',
            sourceReference: str_repeat('a', 40),
        );
        $missingReference = $verifier->verify(
            owner: 'k2gl',
            repo: 'dsse',
            artifactPath: $this->artifact,
            packageName: 'k2gl/dsse',
        );

        // assert
        fact($repositoryMismatch->isFailure())->true();
        fact($repositoryMismatch->message)->containsString('trusted release workflow');
        fact($missingReference->isFailure())->true();
        fact($missingReference->message)->containsString('full, consistent Composer source reference');
    }

    public function testReleasePolicyRejectsValidSignatureFromAnotherCommit(): void
    {
        // arrange
        $body = json_encode(['attestations' => [['bundle' => json_decode($this->fixture('bundle-provenance.json'), true)]]]);
        $policy = new Policy(requireReleaseProvenanceFor: ['sigstore/sigstore-js' => 'sigstore/sigstore-js/.github/workflows/release.yml']);
        $verifier = $this->verifier(fn (): string => (string) $body, $policy);

        // act
        $result = $verifier->verify(
            owner: 'sigstore',
            repo: 'sigstore-js',
            artifactPath: $this->artifact,
            packageName: 'sigstore/sigstore-js',
            sourceReference: str_repeat('0', 40),
        );

        // assert
        fact($result->isFailure())->true();
        fact($result->message)->containsString('source digest');
    }

    public function testRejectsAnSbomEvenIfTheLookupReturnsIt(): void
    {
        // arrange: change the predicate type; the resulting statement must
        // be rejected before attempting signature verification.
        $bundle = json_decode($this->fixture('bundle-provenance.json'), true, flags: JSON_THROW_ON_ERROR);
        $statement = json_decode(base64_decode($bundle['dsseEnvelope']['payload']), true, flags: JSON_THROW_ON_ERROR);
        $statement['predicateType'] = 'https://spdx.dev/Document';
        $bundle['dsseEnvelope']['payload'] = base64_encode(json_encode($statement, JSON_THROW_ON_ERROR));
        $response = json_encode(['attestations' => [['bundle' => $bundle]]], JSON_THROW_ON_ERROR);

        // act
        $result = $this->verifier(fn (): string => $response)->verify('sigstore', 'sigstore-js', $this->artifact);

        // assert
        fact($result->isFailure())->true();
        fact($result->message)->containsString('not SLSA build provenance');
    }

    public function testFetchesOnlyProvenanceAttestations(): void
    {
        // arrange
        $verifier = $this->verifier(function (string $url): ?string {
            fact($url)->endsWith('?predicate_type=provenance');

            return null;
        });

        // act + assert
        fact($verifier->verify('k2gl', 'dsse', $this->artifact)->hasAttestation())->false();
    }

    private function verifier(callable $fetch, ?Policy $policy = null): AttestationVerifier
    {
        return new AttestationVerifier(
            Closure::fromCallable($fetch),
            TrustedRoot::fromJson($this->fixture('trusted-root-public-good.json')),
            $policy ?? new Policy,
        );
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(__DIR__ . '/fixtures/' . $name);
    }
}
