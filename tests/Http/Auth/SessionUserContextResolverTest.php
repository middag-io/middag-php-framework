<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Auth;

use Middag\Framework\Bus\Contract\UserContextResolverInterface;
use Middag\Framework\Http\Auth\SessionUserContextResolver;
use Middag\Framework\Tests\Http\Support\StandaloneSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(SessionUserContextResolver::class)]
final class SessionUserContextResolverTest extends TestCase
{
    #[Test]
    public function satisfiesTheBusContract(): void
    {
        $resolver = new SessionUserContextResolver(StandaloneSession::authenticator());

        $this->assertInstanceOf(UserContextResolverInterface::class, $resolver);
    }

    #[Test]
    public function returnsNullWhenUnauthenticated(): void
    {
        $resolver = new SessionUserContextResolver(StandaloneSession::authenticator());

        $this->assertNull($resolver->getCurrentUserId());
    }

    #[Test]
    public function returnsAuthenticatedUserId(): void
    {
        $auth = StandaloneSession::authenticator();
        $auth->login(1234);

        $this->assertSame(1234, (new SessionUserContextResolver($auth))->getCurrentUserId());
    }

    #[Test]
    public function keepsAStringIdAsAString(): void
    {
        $auth = StandaloneSession::authenticator();
        $auth->login('0190d5b4-7a33-7c2e-9f3e-5b7d2c1a8e44');

        $this->assertSame('0190d5b4-7a33-7c2e-9f3e-5b7d2c1a8e44', (new SessionUserContextResolver($auth))->getCurrentUserId());
    }
}
