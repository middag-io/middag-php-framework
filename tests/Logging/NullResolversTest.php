<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Logging;

use Middag\Framework\Bus\NullUserContextResolver;
use Middag\Framework\Logging\NullActorResolver;
use Middag\Framework\Logging\NullOriginResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[CoversClass(NullActorResolver::class)]
#[CoversClass(NullOriginResolver::class)]
#[CoversClass(NullUserContextResolver::class)]
final class NullResolversTest extends TestCase
{
    protected function tearDown(): void
    {
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
    }

    public function testActorResolverAlwaysReturnsSystem(): void
    {
        self::assertSame('system', (new NullActorResolver())->resolve());
    }

    public function testOriginResolverReturnsCliUnderCliSapi(): void
    {
        if (PHP_SAPI !== 'cli') {
            self::markTestSkipped('only meaningful under CLI SAPI');
        }

        self::assertSame('cli', (new NullOriginResolver())->resolve());
    }

    public function testTheOriginIsTheOneThatATrustedProxySays(): void
    {
        $server = ['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_FOR' => '203.0.113.7', 'HTTP_FORWARDED' => 'for=198.51.100.9'];

        self::assertSame('system', NullOriginResolver::ofServer([]));
        self::assertSame('ip:10.0.0.2', NullOriginResolver::ofServer($server), 'nobody is trusted');

        Request::setTrustedProxies(['10.0.0.2'], Request::HEADER_X_FORWARDED_FOR);
        self::assertSame('ip:203.0.113.7', NullOriginResolver::ofServer($server));
        self::assertSame('ip:192.0.2.5', NullOriginResolver::ofServer(['REMOTE_ADDR' => '192.0.2.5'] + $server), 'who is not the proxy writes the header too');

        Request::setTrustedProxies(['10.0.0.2'], Request::HEADER_X_FORWARDED_FOR | Request::HEADER_FORWARDED);
        self::assertSame('ip:10.0.0.2', NullOriginResolver::ofServer($server), 'the two headers disagree');
    }

    public function testUserContextResolverReturnsNull(): void
    {
        self::assertNull((new NullUserContextResolver())->getCurrentUserId());
    }
}
