<?php

declare(strict_types=1);

namespace K2gl\ComposerAttest;

use Composer\Composer;
use Composer\EventDispatcher\EventSubscriberInterface;
use Composer\Factory;
use Composer\IO\IOInterface;
use Composer\Package\PackageInterface;
use Composer\Plugin\Capability\CommandProvider as CommandProviderCapability;
use Composer\Plugin\Capable;
use Composer\Plugin\PluginEvents;
use Composer\Plugin\PluginInterface;
use Composer\Plugin\PostFileDownloadEvent;
use Composer\Util\HttpDownloader;
use K2gl\ComposerAttest\Exception\AttestationException;
use K2gl\ComposerAttest\Internal\GithubRepo;
use K2gl\Sigstore\TrustedRoot;
use Closure;
use Throwable;

/**
 * Verifies GitHub build-provenance attestations for packages as Composer
 * downloads them. On each package dist download it hashes the artifact, looks up
 * the attestation GitHub published for that digest, and verifies the Sigstore
 * bundle — reporting the result, or failing the install under `enforce` mode.
 *
 * Configure via `extra.k2gl-attest` (see {@see Policy}). Packages not hosted on
 * GitHub, or with no attestation, are skipped unless `require-attestation` is set.
 */
final class Plugin implements PluginInterface, EventSubscriberInterface, Capable
{
    private IOInterface $io;

    private Composer $composer;

    private Policy $policy;

    private ?HttpDownloader $attestationDownloader = null;

    private ?TrustedRoot $trustedRoot = null;

    public function activate(Composer $composer, IOInterface $io): void
    {
        $this->composer = $composer;
        $this->io = $io;
        $this->policy = Policy::fromExtra($composer->getPackage()->getExtra());
        $this->attestationDownloader = null;
    }

    public function deactivate(Composer $composer, IOInterface $io): void {}

    public function uninstall(Composer $composer, IOInterface $io): void {}

    /** @return array<class-string, class-string> */
    public function getCapabilities(): array
    {
        return [CommandProviderCapability::class => CommandProvider::class];
    }

    /** @return array<string, string> */
    public static function getSubscribedEvents(): array
    {
        return [PluginEvents::POST_FILE_DOWNLOAD => 'onPostFileDownload'];
    }

    public function onPostFileDownload(PostFileDownloadEvent $event): void
    {
        if ($this->policy->isOff() || $event->getType() !== 'package') {
            return;
        }
        $package = $event->getContext();
        $file = $event->getFileName();

        if (! $package instanceof PackageInterface || ! is_string($file)) {
            return;
        }
        $repo = GithubRepo::fromPackage($package->getDistUrl(), $package->getSourceUrl());

        if ($repo === null) {
            return; // not a GitHub-hosted package; nothing to check against
        }
        try {
            $result = (new AttestationVerifier($this->fetcher(), $this->trustedRoot(), $this->policy))
                ->verify($repo[0], $repo[1], $file);
        } catch (Throwable $e) {
            $result = VerificationResult::failed('verification could not run: ' . $e->getMessage());
        }

        $this->report($package->getName(), $result);
        $this->emitVsa($package, $file, $result);
    }

    private function emitVsa(PackageInterface $package, string $file, VerificationResult $result): void
    {
        if (! $result->isVerified() || $result->digest === null) {
            return;
        }

        try {
            $path = (new VsaEmitter($this->policy))->write(
                packageName: $package->getName(),
                version: $package->getPrettyVersion(),
                artifactName: basename($file),
                digest: $result->digest,
                timeVerified: gmdate('Y-m-d\TH:i:s\Z'),
            );
        } catch (Throwable $e) {
            $this->io->writeError(sprintf('  <warning>! could not write VSA for %s: %s</warning>', $package->getName(), $e->getMessage()));

            return;
        }

        if ($path !== null) {
            $this->io->write(sprintf('  <info>→ VSA written</info> %s', $path), true, IOInterface::VERBOSE);
        }
    }

    private function report(string $package, VerificationResult $result): void
    {
        if ($result->isVerified()) {
            $this->io->write(sprintf('  <info>✓ attestation verified</info> for %s (%s)', $package, $result->message));

            return;
        }

        if (! $result->hasAttestation()) {
            if ($this->policy->requireAttestation) {
                $this->fail(sprintf('%s has no build-provenance attestation', $package));
            }
            $this->io->write(sprintf('  <comment>· no attestation</comment> for %s', $package), true, IOInterface::VERBOSE);

            return;
        }
        $this->fail(sprintf('attestation for %s did not verify: %s', $package, $result->message));
    }

    private function fail(string $message): void
    {
        if ($this->policy->isEnforcing()) {
            throw new AttestationException($message);
        }
        $this->io->writeError(sprintf('  <warning>! %s</warning>', $message));
    }

    /** @return Closure(string): ?string */
    private function fetcher(): Closure
    {
        // Waiting on the package downloader here can dispatch another POST_FILE_DOWNLOAD.
        $downloader = $this->attestationDownloader ??= Factory::createHttpDownloader($this->io, $this->composer->getConfig());

        return static function (string $url) use ($downloader): ?string {
            try {
                return $downloader->get($url, ['http' => ['header' => ['Accept: application/vnd.github+json']]])->getBody();
            } catch (Throwable) {
                return null; // 404 (no attestation) or a transport error — treated as "absent"
            }
        };
    }

    private function trustedRoot(): TrustedRoot
    {
        return $this->trustedRoot ??= TrustedRoot::fromSigstorePublicGood();
    }
}
