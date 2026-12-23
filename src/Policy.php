<?php

declare(strict_types=1);

namespace K2gl\ComposerAttest;

use InvalidArgumentException;

/**
 * How the plugin behaves, read from the root package's
 * `extra.k2gl-attest` block:
 *
 * ```json
 * "extra": {
 *   "k2gl-attest": {
 *     "mode": "warn",
 *     "require-attestation": false,
 *     "issuer": "https://token.actions.githubusercontent.com"
 *   }
 * }
 * ```
 *
 * - `mode` — `warn` (log and continue), `enforce` (fail the install on a bad or,
 *   where required, a missing attestation), or `off`.
 * - `require-attestation` — require attestations for all checkable packages.
 * - `require-attestation-for` — require attestations for these exact package names.
 * - `require-release-provenance-for` — pin trusted workflows and the source revision for named packages.
 * - `issuer` — the OIDC issuer the signing certificate must carry.
 * - `emit-vsa` — after a package verifies, write a SLSA Verification Summary
 *   Attestation (VSA) recording the outcome.
 * - `vsa-dir` — where those VSA files are written (default `.attestations/vsa`).
 * - `vsa-sign-key` — path to a PEM private key; when set, each VSA is signed into
 *   a DSSE envelope instead of written as a bare statement.
 */
final class Policy
{
    public const MODE_OFF = 'off';
    public const MODE_WARN = 'warn';
    public const MODE_ENFORCE = 'enforce';

    private const DEFAULT_ISSUER = 'https://token.actions.githubusercontent.com';

    private const DEFAULT_VSA_DIR = '.attestations/vsa';

    /**
     * @param self::MODE_* $mode
     * @param list<string> $requireAttestationFor
     * @param array<string, string> $requireReleaseProvenanceFor package names mapped to exact GitHub release workflows
     */
    public function __construct(
        public readonly string $mode = self::MODE_WARN,
        public readonly bool $requireAttestation = false,
        public readonly string $issuer = self::DEFAULT_ISSUER,
        public readonly bool $emitVsa = false,
        public readonly string $vsaDir = self::DEFAULT_VSA_DIR,
        public readonly ?string $vsaSignKey = null,
        public readonly array $requireAttestationFor = [],
        public readonly array $requireReleaseProvenanceFor = [],
    ) {
        self::validateRequiredPackages($requireAttestationFor);
        self::validateReleaseWorkflows($requireReleaseProvenanceFor);
    }

    /** @param array<string, mixed> $extra the root package's `extra` array */
    public static function fromExtra(array $extra): self
    {
        $config = $extra['k2gl-attest'] ?? null;

        if (! is_array($config)) {
            return new self;
        }
        $mode = $config['mode'] ?? self::MODE_WARN;

        return new self(
            mode: in_array($mode, [self::MODE_OFF, self::MODE_WARN, self::MODE_ENFORCE], true) ? $mode : self::MODE_WARN,
            requireAttestation: (bool) ($config['require-attestation'] ?? false),
            issuer: is_string($config['issuer'] ?? null) && $config['issuer'] !== '' ? $config['issuer'] : self::DEFAULT_ISSUER,
            emitVsa: (bool) ($config['emit-vsa'] ?? false),
            vsaDir: is_string($config['vsa-dir'] ?? null) && $config['vsa-dir'] !== '' ? $config['vsa-dir'] : self::DEFAULT_VSA_DIR,
            vsaSignKey: is_string($config['vsa-sign-key'] ?? null) && $config['vsa-sign-key'] !== '' ? $config['vsa-sign-key'] : null,
            requireAttestationFor: self::validateRequiredPackages(array_key_exists('require-attestation-for', $config) ? $config['require-attestation-for'] : []),
            requireReleaseProvenanceFor: self::validateReleaseWorkflows(array_key_exists('require-release-provenance-for', $config) ? $config['require-release-provenance-for'] : []),
        );
    }

    public function requiresAttestation(string $package): bool
    {
        return $this->requireAttestation || $this->isExplicitlyRequired($package);
    }

    public function isExplicitlyRequired(string $package): bool
    {
        return in_array($package, $this->requireAttestationFor, true) || isset($this->requireReleaseProvenanceFor[$package]);
    }

    /** @return list<string> */
    private static function validateRequiredPackages(mixed $packages): array
    {
        if (! is_array($packages) || ! array_is_list($packages)) {
            throw new InvalidArgumentException('require-attestation-for must be a list of exact Composer package names');
        }

        foreach ($packages as $package) {
            if (! self::isPackageName($package)) {
                throw new InvalidArgumentException('require-attestation-for must contain only exact Composer package names');
            }
        }

        return $packages;
    }

    /** @return array<string, string> */
    private static function validateReleaseWorkflows(mixed $workflows): array
    {
        if (! is_array($workflows)) {
            throw new InvalidArgumentException('require-release-provenance-for must map Composer package names to GitHub workflows');
        }

        foreach ($workflows as $package => $workflow) {
            if (! self::isPackageName($package)) {
                throw new InvalidArgumentException('require-release-provenance-for requires exact Composer package names');
            }

            if (! is_string($workflow) || preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+/\.github/workflows/[A-Za-z0-9_.-]+\.ya?ml$#D', $workflow) !== 1) {
                throw new InvalidArgumentException('require-release-provenance-for requires exact owner/repository/.github/workflows/file.yml values');
            }
        }

        return $workflows;
    }

    private static function isPackageName(mixed $package): bool
    {
        return is_string($package) && preg_match('#^[a-z0-9]([_.-]?[a-z0-9]+)*/[a-z0-9](([_.]|-{1,2})?[a-z0-9]+)*$#D', $package) === 1;
    }

    public function isOff(): bool
    {
        return $this->mode === self::MODE_OFF;
    }

    public function isEnforcing(): bool
    {
        return $this->mode === self::MODE_ENFORCE;
    }
}
