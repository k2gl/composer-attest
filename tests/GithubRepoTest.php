<?php

declare(strict_types=1);

namespace K2gl\ComposerAttest\Tests;

use Composer\Package\Package;
use K2gl\ComposerAttest\Internal\GithubRepo;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function K2gl\PHPUnitFluentAssertions\fact;

#[CoversClass(GithubRepo::class)]
final class GithubRepoTest extends TestCase
{
    /** @return iterable<string, array{?string, ?string, ?array{0:string,1:string}}> */
    public static function cases(): iterable
    {
        yield 'api dist zipball' => ['https://api.github.com/repos/k2gl/dsse/zipball/abc123', null, ['k2gl', 'dsse']];
        yield 'git source with .git' => [null, 'https://github.com/k2gl/sigstore-verify.git', ['k2gl', 'sigstore-verify']];
        yield 'ssh source' => [null, 'git@github.com:k2gl/enum.git', ['k2gl', 'enum']];
        yield 'dist preferred over source' => ['https://api.github.com/repos/owner/repo/zipball/x', 'https://github.com/other/thing.git', ['owner', 'repo']];
        yield 'gitlab is not github' => ['https://gitlab.com/foo/bar/-/archive/x.zip', 'https://gitlab.com/foo/bar.git', null];
        yield 'packagist mirror dist falls back to source' => ['https://repo.packagist.org/dist/x.zip', 'https://github.com/k2gl/tuf.git', ['k2gl', 'tuf']];
        yield 'nothing' => [null, null, null];
    }

    #[DataProvider('sourceReferences')]
    public function testExtractsAConsistentImmutableReference(?string $source, ?string $dist, ?string $expected): void
    {
        // arrange
        $package = new Package(name: 'k2gl/dsse', version: '1.0.0.0', prettyVersion: '1.0.0');
        $package->setSourceReference($source);
        $package->setDistReference($dist);

        // act + assert
        fact(GithubRepo::sourceReference($package))->is($expected);
    }

    /** @return iterable<string, array{?string, ?string, ?string}> */
    public static function sourceReferences(): iterable
    {
        $sha = '04ccd754d64e95e141350cf6eab324e604433b73';

        yield 'matching references' => [$sha, $sha, $sha];
        yield 'dist only' => [null, $sha, $sha];
        yield 'source only' => [$sha, null, $sha];
        yield 'uppercase' => [strtoupper($sha), $sha, $sha];
        yield 'branch' => ['main', null, null];
        yield 'short SHA' => ['04ccd754', null, null];
        yield 'missing' => [null, null, null];
        yield 'dist mismatch' => [$sha, str_repeat('0', 40), null];
    }

    #[DataProvider('cases')]
    public function testExtractsOwnerAndRepo(?string $dist, ?string $source, ?array $expected): void
    {
        fact(GithubRepo::fromPackage($dist, $source))->is($expected);
    }
}
