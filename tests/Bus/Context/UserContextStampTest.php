<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Context;

use InvalidArgumentException;
use Middag\Framework\Bus\Context\Impersonation;
use Middag\Framework\Bus\Context\UserContextStamp;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(UserContextStamp::class)]
final class UserContextStampTest extends TestCase
{
    #[Test]
    public function carriesIntOrStringAndRefusesEmpty(): void
    {
        $this->assertSame(7, (new UserContextStamp(7))->getUserId());
        $this->assertSame('0190d5b4-7a33-7c2e-9f3e-5b7d2c1a8e44', (new UserContextStamp('0190d5b4-7a33-7c2e-9f3e-5b7d2c1a8e44'))->getUserId());
        $this->assertSame('42', (new UserContextStamp('42'))->getUserId());
        $this->assertNull((new UserContextStamp(null))->getUserId());

        $this->expectException(InvalidArgumentException::class);

        new UserContextStamp('');
    }

    #[Test]
    public function carriesWhoActsBesideThePersonAndNeverWithoutOne(): void
    {
        $impersonation = new Impersonation(7, ['course' => 3]);

        $this->assertNull((new UserContextStamp(42))->getImpersonation());
        $this->assertSame($impersonation, (new UserContextStamp(42, $impersonation))->getImpersonation());

        $this->expectException(InvalidArgumentException::class);

        new UserContextStamp(null, $impersonation);
    }

    /**
     * What PHP's own serializer wrote before the stamp said who acts. The object
     * is built with no constructor, so that part is not there.
     */
    #[Test]
    public function aStampQueuedBeforeItSaidWhoActsNamesNobody(): void
    {
        $stamp = unserialize(str_replace('|', "\0", 'O:45:"Middag\Framework\Bus\Context\UserContextStamp":1:{s:53:"|Middag\Framework\Bus\Context\UserContextStamp|userId";i:42;}'));

        $this->assertInstanceOf(UserContextStamp::class, $stamp);
        $this->assertSame(42, $stamp->getUserId());
        $this->assertNull($stamp->getImpersonation());
    }
}
