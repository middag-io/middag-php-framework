<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Architecture;

use FilesystemIterator;
use LogicException;
use Middag\Framework\Http\Session\HostSessionStorage;
use Middag\Framework\Http\Session\SessionStorageFactory;
use Middag\Framework\Http\Session\SessionTarget;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;
use SplFileInfo;

/**
 * The framework never builds a raw `PhpBridgeSessionStorage`: it would inherit
 * `regenerate()` and change the session id behind the host's session manager. A
 * host gets only a {@see HostSessionStorage}, and a standalone composition with
 * an active session refuses to start.
 *
 * @internal
 */
#[CoversNothing]
final class NoRawPhpBridgeStorageTest extends TestCase
{
    #[Test]
    public function srcNeverBuildsAPhpBridgeStorage(): void
    {
        $offenders = [];
        $seen = 0;

        /** @var iterable<string, SplFileInfo> $files */
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(\dirname(__DIR__, 2) . '/src', FilesystemIterator::SKIP_DOTS));

        foreach ($files as $path => $file) {
            if ('php' !== $file->getExtension()) {
                continue;
            }

            ++$seen;

            if (1 === preg_match('/new\s+\\\?(?:[\w\\\]*\\\)?PhpBridgeSessionStorage\b/', (string) file_get_contents($path))) {
                $offenders[] = $path;
            }
        }

        $this->assertGreaterThan(0, $seen, 'the scan found no file');
        $this->assertSame([], $offenders, 'a raw PhpBridgeSessionStorage is built in src/');
    }

    #[Test]
    public function aHostGetsOnlyAHostSessionStorage(): void
    {
        $parameter = (new ReflectionMethod(SessionStorageFactory::class, '__construct'))->getParameters()[4];

        $this->assertSame('hostStorage', $parameter->getName());
        $this->assertSame('?' . HostSessionStorage::class, (string) $parameter->getType());
    }

    #[Test]
    public function aStandaloneWithAnActiveSessionThrows(): void
    {
        $factory = new SessionStorageFactory(
            SessionTarget::Standalone,
            sessionStatus: static fn (): int => \PHP_SESSION_ACTIVE,
            headersSent: static fn (): bool => false,
            sapi: 'fpm-fcgi',
        );

        $this->expectException(LogicException::class);

        $factory->create();
    }
}
