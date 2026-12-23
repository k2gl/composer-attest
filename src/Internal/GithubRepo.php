<?php

declare(strict_types=1);

namespace K2gl\ComposerAttest\Internal;

use Composer\Package\PackageInterface;

/**
 * Pulls the owner/repo out of a package's dist or source URL, for GitHub-hosted
 * packages. Handles the API dist form (api.github.com/repos/owner/repo/zipball/…)
 * and the git source form (github.com/owner/repo(.git)).
 *
 * @internal
 */
final class GithubRepo
{
    /**
     * @return array{0: string, 1: string}|null [owner, repo], or null if not GitHub
     */
    public static function fromPackage(?string $distUrl, ?string $sourceUrl): ?array
    {
        foreach ([$distUrl, $sourceUrl] as $url) {
            if (! is_string($url) || $url === '') {
                continue;
            }

            if (preg_match('#api\.github\.com/repos/([^/]+)/([^/]+)#', $url, $m) === 1) {
                return [$m[1], self::trimGit($m[2])];
            }

            if (preg_match('#github\.com[:/]([^/]+)/([^/\s]+?)(?:\.git)?(?:/|$)#', $url, $m) === 1) {
                return [$m[1], self::trimGit($m[2])];
            }
        }

        return null;
    }

    /** @return array{0: string, 1: string}|null */
    public static function fromDist(PackageInterface $package): ?array
    {
        $dist = $package->getDistUrl();

        if ($dist === null || $package->getDistType() === 'path') {
            return null;
        }

        return self::fromPackage($dist, $package->getSourceUrl());
    }

    /** A full immutable GitHub revision, with consistent Composer dist and source references. */
    public static function sourceReference(PackageInterface $package): ?string
    {
        $source = $package->getSourceReference();
        $dist = $package->getDistReference();
        $reference = $source ?? $dist;

        if ($reference === null || preg_match('/^[0-9a-f]{40}$/iD', $reference) !== 1) {
            return null;
        }

        if ($source !== null && $dist !== null && strcasecmp($source, $dist) !== 0) {
            return null;
        }

        return strtolower($reference);
    }

    private static function trimGit(string $repo): string
    {
        return preg_replace('/\.git$/', '', $repo) ?? $repo;
    }
}
