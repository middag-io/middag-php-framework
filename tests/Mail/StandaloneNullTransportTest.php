<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Mail;

use Middag\Framework\Mail\MailerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mime\Email;

/**
 * @internal
 */
#[CoversClass(MailerFactory::class)]
final class StandaloneNullTransportTest extends TestCase
{
    #[Test]
    public function theDefaultMailerIsSymfonyMailerOverTheNullTransport(): void
    {
        $this->assertInstanceOf(Mailer::class, MailerFactory::create());
        $this->assertSame('null://', (string) MailerFactory::transport());
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function sendingDropsTheMessageWithoutAnError(): void
    {
        MailerFactory::create()->send((new Email())->from('a@example.com')->to('b@example.com')->subject('s')->text('t'));
    }
}
