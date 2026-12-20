<?php

declare(strict_types=1);

namespace K2gl\ComposerAttest\Tests;

use Composer\Downloader\TransportException;
use Composer\Util\Http\Response;
use Composer\Util\HttpDownloader;
use K2gl\ComposerAttest\Internal\GithubAttestations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function K2gl\PHPUnitFluentAssertions\fact;

#[CoversClass(GithubAttestations::class)]
final class GithubAttestationsTest extends TestCase
{
    private const URL = 'https://api.github.com/repos/k2gl/dsse/attestations/sha256:123';

    public function testReturnsSuccessfulResponse(): void
    {
        $downloader = $this->createStub(HttpDownloader::class);
        $downloader->method('get')->willReturn(new Response(['url' => self::URL], 200, [], '{"attestations":[]}'));

        fact(GithubAttestations::fetcher($downloader)(self::URL))->is('{"attestations":[]}');
    }

    public function testNotFoundReturnsNull(): void
    {
        $exception = new TransportException('Not Found', 404);
        $exception->setStatusCode(404);
        $downloader = $this->createStub(HttpDownloader::class);
        $downloader->method('get')->willThrowException($exception);

        fact(GithubAttestations::fetcher($downloader)(self::URL))->is(null);
    }

    #[DataProvider('failedStatuses')]
    public function testOtherTransportErrorsPropagate(?int $status): void
    {
        $exception = new TransportException('Request failed', $status ?? 404);
        $exception->setStatusCode($status);
        $downloader = $this->createStub(HttpDownloader::class);
        $downloader->method('get')->willThrowException($exception);

        fact(fn () => GithubAttestations::fetcher($downloader)(self::URL))
            ->throws(TransportException::class, 'Request failed');
    }

    public static function failedStatuses(): iterable
    {
        yield 'unauthorized' => [401];
        yield 'forbidden' => [403];
        yield 'rate limited' => [429];
        yield 'server error' => [503];
        yield 'transport failure with ambiguous exception code' => [null];
    }
}
