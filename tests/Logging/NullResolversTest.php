<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Logging;

use Middag\Framework\Bus\NullUserContextResolver;
use Middag\Framework\Logging\NullActorResolver;
use Middag\Framework\Logging\NullOriginResolver;
use Middag\Framework\Logging\WorkInHand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(NullActorResolver::class)]
#[CoversClass(NullOriginResolver::class)]
#[CoversClass(NullUserContextResolver::class)]
final class NullResolversTest extends TestCase
{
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

    public function testTheOriginIsTheWayInAndNeverTheAddress(): void
    {
        $server = ['REMOTE_ADDR' => '203.0.113.7', 'HTTP_X_FORWARDED_FOR' => '198.51.100.9'];

        self::assertSame('web', NullOriginResolver::ofServer($server));
        self::assertSame('web', NullOriginResolver::ofServer(['HTTP_X_INERTIA' => 'true', 'HTTP_ACCEPT' => 'application/json'] + $server));
        self::assertSame('rest', NullOriginResolver::ofServer(['HTTP_ACCEPT' => 'application/json'] + $server));
    }

    public function testTheOriginOfAWorkIsTheOneThatTheWorkerSays(): void
    {
        $work = new WorkInHand();
        $work->origin = 'task';

        self::assertSame('task', (new NullOriginResolver($work))->resolve());
    }

    public function testUserContextResolverReturnsNull(): void
    {
        self::assertNull((new NullUserContextResolver())->getCurrentUserId());
    }
}
