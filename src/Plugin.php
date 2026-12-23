<?php

declare(strict_types=1);

namespace K2gl\ComposerAttest;

use Composer\Composer;
use Composer\DependencyResolver\Operation\InstallOperation;
use Composer\DependencyResolver\Operation\OperationInterface;
use Composer\DependencyResolver\Operation\UpdateOperation;
use Composer\EventDispatcher\EventSubscriberInterface;
use Composer\Exception\IrrecoverableDownloadException;
use Composer\Factory;
use Composer\IO\IOInterface;
use Composer\Installer\InstallerEvent;
use Composer\Installer\InstallerEvents;
use Composer\Installer\PackageEvent;
use Composer\Installer\PackageEvents;
use Composer\Package\PackageInterface;
use Composer\Plugin\Capability\CommandProvider as CommandProviderCapability;
use Composer\Plugin\Capable;
use Composer\Plugin\PluginEvents;
use Composer\Plugin\PluginInterface;
use Composer\Plugin\PostFileDownloadEvent;
use Composer\Util\HttpDownloader;
use K2gl\ComposerAttest\Internal\GithubAttestations;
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
 * Configure via `extra.k2gl-attest` (see {@see Policy}). Require attestations
 * for all verifiable packages or for named dependencies.
 */
final class Plugin implements PluginInterface, EventSubscriberInterface, Capable
{
    private IOInterface $io;

    private Composer $composer;

    private Policy $policy;

    private ?HttpDownloader $attestationDownloader = null;

    private ?TrustedRoot $trustedRoot = null;

    /** @var array<string, true> */
    private array $unavailableDistReported = [];

    public function activate(Composer $composer, IOInterface $io): void
    {
        $this->composer = $composer;
        $this->io = $io;
        $this->policy = Policy::fromExtra($composer->getPackage()->getExtra());
        $this->attestationDownloader = null;
        $this->unavailableDistReported = [];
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
        return [
            PluginEvents::POST_FILE_DOWNLOAD => 'onPostFileDownload',
            InstallerEvents::PRE_OPERATIONS_EXEC => 'onPreOperationsExec',
            PackageEvents::PRE_PACKAGE_INSTALL => 'onPrePackageOperation',
            PackageEvents::PRE_PACKAGE_UPDATE => 'onPrePackageOperation',
        ];
    }

    public function onPreOperationsExec(InstallerEvent $event): void
    {
        if ($this->policy->isOff() || ! $event->isExecutingOperations()) {
            return;
        }

        foreach ($event->getTransaction()?->getOperations() ?? [] as $operation) {
            $package = self::operationPackage($operation);

            if ($package !== null && $this->policy->isExplicitlyRequired($package->getName()) && GithubRepo::fromDist($package) === null) {
                $this->reportUnavailableDist($package);
            }
        }
    }

    public function onPrePackageOperation(PackageEvent $event): void
    {
        if ($this->policy->isOff()) {
            return;
        }

        $package = self::operationPackage($event->getOperation());

        if ($package === null || ! $this->policy->isExplicitlyRequired($package->getName())) {
            return;
        }

        if (GithubRepo::fromDist($package) === null) {
            $this->reportUnavailableDist($package);
        } elseif ($package->getInstallationSource() === 'source') {
            $this->fail(sprintf('verification could not run for %s: installation from source', $package->getName()));
        }
    }

    public function onPostFileDownload(PostFileDownloadEvent $event): void
    {
        if ($this->policy->isOff() || $event->getType() !== 'package') {
            return;
        }
        $package = $event->getContext();
        $file = $event->getFileName();

        if (! $package instanceof PackageInterface) {
            return;
        }
        $repo = GithubRepo::fromDist($package);

        if ($repo === null || ! is_string($file)) {
            if ($this->policy->isExplicitlyRequired($package->getName())) {
                $this->reportUnavailableDist($package);
            }

            return;
        }
        try {
            $result = (new AttestationVerifier($this->fetcher(), $this->trustedRoot(), $this->policy))
                ->verify(
                    owner: $repo[0],
                    repo: $repo[1],
                    artifactPath: $file,
                    packageName: $package->getName(),
                    sourceReference: GithubRepo::sourceReference($package),
                );
        } catch (Throwable $e) {
            $result = VerificationResult::failed('verification could not run: ' . $e->getMessage());
        }

        $this->report($package->getName(), $result);
        $this->emitVsa($package, $file, $result);
    }

    private static function operationPackage(OperationInterface $operation): ?PackageInterface
    {
        return match (true) {
            $operation instanceof InstallOperation => $operation->getPackage(),
            $operation instanceof UpdateOperation => $operation->getTargetPackage(),
            default => null,
        };
    }

    private function reportUnavailableDist(PackageInterface $package): void
    {
        $key = $package->getName() . '@' . $package->getVersion();

        if (! isset($this->unavailableDistReported[$key])) {
            $this->fail(sprintf('verification could not run for %s: no verifiable GitHub dist', $package->getName()));
            $this->unavailableDistReported[$key] = true;
        }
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
            if ($this->policy->requiresAttestation($package)) {
                $this->fail(sprintf('%s has no build-provenance attestation', $package));

                return;
            }
            $this->io->write(sprintf('  <comment>· no attestation</comment> for %s', $package), true, IOInterface::VERBOSE);

            return;
        }
        $this->fail(sprintf('attestation for %s did not verify: %s', $package, $result->message));
    }

    private function fail(string $message): void
    {
        if ($this->policy->isEnforcing()) {
            // Composer must not retry a failed verification by installing from source.
            throw new IrrecoverableDownloadException($message);
        }
        $this->io->writeError(sprintf('  <warning>! %s</warning>', $message));
    }

    /** @return Closure(string): ?string */
    private function fetcher(): Closure
    {
        // Waiting on the package downloader here can dispatch another POST_FILE_DOWNLOAD.
        $downloader = $this->attestationDownloader ??= Factory::createHttpDownloader($this->io, $this->composer->getConfig());

        return GithubAttestations::fetcher($downloader);
    }

    private function trustedRoot(): TrustedRoot
    {
        return $this->trustedRoot ??= TrustedRoot::fromSigstorePublicGood();
    }
}
