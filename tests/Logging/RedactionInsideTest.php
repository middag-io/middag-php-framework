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

use Middag\Framework\Logging\Redactor\DefaultSecretRedactor;
use Middag\Framework\Logging\Redactor\SecretTextRedactor;
use Middag\Framework\Logging\Redactor\ThrowableTextRedactor;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Stringable;

/**
 * What is inside an object or an encoded address is hidden too.
 *
 * @internal
 */
#[CoversClass(SecretTextRedactor::class)]
#[CoversClass(ThrowableTextRedactor::class)]
final class RedactionInsideTest extends TestCase
{
    #[Test]
    public function aSecretInsideAnObjectIsHiddenAndAPlainObjectStays(): void
    {
        $dto = new stdClass();
        $dto->user = 'ana';
        $dto->password = 'hunter2';
        $text = new class implements Stringable {
            public function __toString(): string
            {
                return 'token=abc123';
            }
        };
        $plain = new stdClass();
        $plain->user = 'ana';

        $context = (new ThrowableTextRedactor(new DefaultSecretRedactor()))->redactContext(['dto' => $dto, 'text' => $text, 'plain' => $plain]);

        self::assertSame(['user' => 'ana', 'password' => DefaultSecretRedactor::REDACTED], $context['dto']);
        self::assertSame('token=' . DefaultSecretRedactor::REDACTED, $context['text']);
        self::assertSame($plain, $context['plain']);
    }

    #[Test]
    public function aStreamIsNotReadOnTheWay(): void
    {
        $body = (new Psr17Factory())->createStream('token=abc123');
        $body->rewind();

        $context = (new ThrowableTextRedactor(new DefaultSecretRedactor()))->redactContext(['body' => $body]);

        self::assertSame($body, $context['body']);
        self::assertSame('token=abc123', $body->getContents());
    }

    #[Test]
    #[DataProvider('addresses')]
    public function anAddressIsReadAsWhoReceivesItReadsIt(string $text, string $expected): void
    {
        self::assertSame($expected, (new SecretTextRedactor(new DefaultSecretRedactor()))->redact($text));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function addresses(): iterable
    {
        yield 'nested name' => ['GET /a?user[password]=hunter2&x=1', 'GET /a?user[password]=[REDACTED]&x=1'];

        yield 'nested name in double quotes' => ['user["password"]=hunter2', 'user["password"]=[REDACTED]'];

        yield 'nested name in single quotes' => ["user['password']=hunter2", "user['password']=[REDACTED]"];

        yield 'encoded nested name' => ['GET /a?user%5Bpassword%5D=hunter2', 'GET /a?user%5Bpassword%5D=[REDACTED]'];

        yield 'encoded address' => ['/a?next=https%3A%2F%2Fapp.example.org%2Fb%3Ftoken%3Dabc123&x=1', '/a?next=[REDACTED]&x=1'];

        yield 'encoded credentials' => ['to https%3A%2F%2Fana%3Ahunter2%40app.example.org', 'to [REDACTED]'];

        yield 'encoded and harmless' => ['/a?next=https%3A%2F%2Fapp.example.org%2Fb', '/a?next=https%3A%2F%2Fapp.example.org%2Fb'];
    }
}
