<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Security;

use Middag\Framework\Http\Security\AccessDefault;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * FW-020: the access default agrees with the authenticator, `RequireLogin`
 * with one bound and `Public` without one.
 *
 * @internal
 */
#[CoversClass(AccessDefault::class)]
final class AccessDefaultTest extends TestCase
{
    #[Test]
    public function aBoundAuthenticatorRequiresLogin(): void
    {
        self::assertSame(AccessDefault::RequireLogin, AccessDefault::forAuthenticator(true));
    }

    #[Test]
    public function noAuthenticatorMeansPublic(): void
    {
        self::assertSame(AccessDefault::Public, AccessDefault::forAuthenticator(false));
    }
}
