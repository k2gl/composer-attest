<?php

declare(strict_types=1);

namespace K2gl\ComposerAttest\Tests;

use InvalidArgumentException;
use K2gl\ComposerAttest\Policy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function K2gl\PHPUnitFluentAssertions\fact;

#[CoversClass(Policy::class)]
final class PolicyTest extends TestCase
{
    public function testDefaultsToWarn(): void
    {
        $policy = Policy::fromExtra([]);

        fact($policy->mode)->is(Policy::MODE_WARN);
        fact($policy->requireAttestation)->false();
        fact($policy->requireAttestationFor)->is([]);
        fact($policy->requiresAttestation('k2gl/dsse'))->false();
        fact($policy->isOff())->false();
        fact($policy->isEnforcing())->false();
        fact($policy->issuer)->is('https://token.actions.githubusercontent.com');
        fact($policy->emitVsa)->false();
        fact($policy->vsaDir)->is('.attestations/vsa');
        fact($policy->vsaSignKey)->null();
    }

    public function testReadsConfiguredValues(): void
    {
        $policy = Policy::fromExtra(['k2gl-attest' => [
            'mode' => 'enforce',
            'require-attestation' => true,
            'issuer' => 'https://gitlab.example/oidc',
            'emit-vsa' => true,
            'vsa-dir' => 'build/vsa',
            'vsa-sign-key' => '/keys/vsa.pem',
        ]]);

        fact($policy->isEnforcing())->true();
        fact($policy->requireAttestation)->true();
        fact($policy->issuer)->is('https://gitlab.example/oidc');
        fact($policy->emitVsa)->true();
        fact($policy->vsaDir)->is('build/vsa');
        fact($policy->vsaSignKey)->is('/keys/vsa.pem');
    }

    public function testRequiresOnlyNamedPackages(): void
    {
        $policy = Policy::fromExtra(['k2gl-attest' => [
            'mode' => 'enforce',
            'require-attestation-for' => ['k2gl/dsse', 'k2gl/signed-note'],
        ]]);

        fact($policy->requireAttestationFor)->is(['k2gl/dsse', 'k2gl/signed-note']);
        fact($policy->requiresAttestation('k2gl/dsse'))->true();
        fact($policy->requiresAttestation('k2gl/signed-note'))->true();
        fact($policy->requiresAttestation('k2gl/dsse-extra'))->false();
        fact($policy->requiresAttestation('psr/log'))->false();
    }

    public function testReleaseWorkflowAlsoRequiresAttestation(): void
    {
        // arrange
        $workflows = ['k2gl/dsse' => 'k2gl/dsse/.github/workflows/attest.yml'];

        // act
        $policy = Policy::fromExtra(['k2gl-attest' => ['require-release-provenance-for' => $workflows]]);

        // assert
        fact($policy->requireReleaseProvenanceFor)->is($workflows);
        fact($policy->isExplicitlyRequired('k2gl/dsse'))->true();
        fact($policy->requiresAttestation('k2gl/dsse'))->true();
        fact($policy->requiresAttestation('psr/log'))->false();
    }

    #[DataProvider('invalidWorkflowMaps')]
    public function testRejectsInvalidReleaseWorkflowMap(mixed $workflows): void
    {
        // act + assert
        fact(static fn () => Policy::fromExtra(['k2gl-attest' => ['require-release-provenance-for' => $workflows]]))
            ->throws(InvalidArgumentException::class);
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidWorkflowMaps(): iterable
    {
        yield 'null' => [null];
        yield 'list' => [['k2gl/dsse']];
        yield 'wildcard package' => [['k2gl/*' => 'k2gl/dsse/.github/workflows/attest.yml']];
        yield 'workflow basename' => [['k2gl/dsse' => 'attest.yml']];
        yield 'workflow wildcard' => [['k2gl/dsse' => 'k2gl/dsse/.github/workflows/*.yml']];
        yield 'workflow with ref' => [['k2gl/dsse' => 'k2gl/dsse/.github/workflows/attest.yml@refs/heads/main']];
        yield 'non-string' => [['k2gl/dsse' => true]];
    }

    public function testGlobalRequirementTakesPrecedence(): void
    {
        $policy = new Policy(requireAttestation: true, requireAttestationFor: ['k2gl/dsse']);

        fact($policy->requiresAttestation('k2gl/dsse'))->true();
        fact($policy->requiresAttestation('psr/log'))->true();
        fact($policy->isExplicitlyRequired('psr/log'))->false();
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidPackageLists(): iterable
    {
        yield 'string' => ['k2gl/dsse'];
        yield 'null' => [null];
        yield 'map' => [['package' => 'k2gl/dsse']];
        yield 'non-string' => [[true]];
        yield 'wildcard' => [['k2gl/*']];
        yield 'exclusion' => [['!k2gl/dsse']];
        yield 'uppercase' => [['K2gl/dsse']];
        yield 'empty' => [['']];
        yield 'without vendor' => [['dsse']];
    }

    #[DataProvider('invalidPackageLists')]
    public function testRejectsInvalidPackageLists(mixed $packages): void
    {
        fact(static fn () => Policy::fromExtra(['k2gl-attest' => ['require-attestation-for' => $packages]]))
            ->throws(InvalidArgumentException::class);
    }

    public function testOffMode(): void
    {
        fact(Policy::fromExtra(['k2gl-attest' => ['mode' => 'off']])->isOff())->true();
    }

    public function testUnknownModeFallsBackToWarn(): void
    {
        fact(Policy::fromExtra(['k2gl-attest' => ['mode' => 'nonsense']])->mode)->is(Policy::MODE_WARN);
    }

    public function testMalformedConfigIsIgnored(): void
    {
        fact(Policy::fromExtra(['k2gl-attest' => 'not-an-array'])->mode)->is(Policy::MODE_WARN);
    }
}
