<?php

declare(strict_types=1);

namespace K2gl\ComposerAttest\Internal;

use Closure;
use Composer\Downloader\TransportException;
use Composer\Util\HttpDownloader;
use RuntimeException;

/** @internal */
final class GithubAttestations
{
    /** @return Closure(string): ?string */
    public static function fetcher(HttpDownloader $downloader): Closure
    {
        return static function (string $url) use ($downloader): ?string {
            try {
                $response = $downloader->get($url, ['http' => ['header' => ['Accept: application/vnd.github+json']]]);
            } catch (TransportException $e) {
                // GitHub returns 404 for a digest with no published attestations.
                if ($e->getStatusCode() === 404) {
                    return null;
                }

                throw $e;
            }

            return $response->getBody() ?? throw new RuntimeException('Empty attestation response.');
        };
    }
}
