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

use FilesystemIterator;
use Middag\Framework\Logging\ErrorLogFallbackLogger;
use Middag\Framework\Logging\LoggerFactory;
use Middag\Framework\Logging\NullActorResolver;
use Middag\Framework\Logging\NullOriginResolver;
use Middag\Framework\Logging\RedactingLogger;
use Middag\Framework\Logging\Redactor\DefaultSecretRedactor;
use Middag\Framework\Logging\Redactor\SecretTextRedactor;
use Middag\Framework\Logging\Redactor\ThrowableTextRedactor;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use stdClass;
use Stringable;
use Symfony\Component\Filesystem\Filesystem;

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
    public function noWriterReadsABody(): void
    {
        $factory = new Psr17Factory();
        $body = $factory->createStream('password=hunter2&x=1');
        $body->rewind();

        $message = new class($body) implements Stringable {
            public function __construct(public StreamInterface $body) {}

            public function __toString(): string
            {
                return 'request';
            }
        };
        $context = ['body' => $body, 'nested' => ['deep' => $body], 'holder' => $message];
        $directory = sys_get_temp_dir() . '/middag-stream-' . bin2hex(random_bytes(6));
        $logged = (string) tempnam(sys_get_temp_dir(), 'middag-log');
        $previous = (string) ini_set('error_log', $logged);

        try {
            (new LoggerFactory($directory, new NullActorResolver(), new NullOriginResolver()))->forChannel()->error('sent {body}', $context);
            (new RedactingLogger(new ErrorLogFallbackLogger(), new DefaultSecretRedactor()))->error('sent {body}', $context);

            $written = (string) file_get_contents($logged);

            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
                $written .= (string) file_get_contents($file->getPathname());
            }
        } finally {
            ini_set('error_log', $previous);
            unlink($logged);
            (new Filesystem())->remove($directory);
        }

        self::assertStringContainsString('[stream]', $written);
        self::assertStringNotContainsString('hunter2', $written);
        self::assertSame('password=hunter2&x=1', $body->getContents(), 'its owner still reads all of it');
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

        yield 'nested name in escaped quotes' => ['user[\"password\"]=hunter2', 'user[\"password\"]=[REDACTED]'];

        yield 'nested name with spaces' => ['user[ "password" ]=hunter2', 'user[ "password" ]=[REDACTED]'];

        yield 'value in escaped quotes' => ['password=\"hunter2 x\"', 'password=[REDACTED]'];

        yield 'escaped nested name in a JSON text' => ['{\"user[password]\":\"hunter2\"}', '{\"user[password]\":\"[REDACTED]\"}'];

        yield 'encoded nested name' => ['GET /a?user%5Bpassword%5D=hunter2', 'GET /a?user%5Bpassword%5D=[REDACTED]'];

        yield 'encoded address' => ['/a?next=https%3A%2F%2Fapp.example.org%2Fb%3Ftoken%3Dabc123&x=1', '/a?next=[REDACTED]&x=1'];

        yield 'encoded credentials' => ['to https%3A%2F%2Fana%3Ahunter2%40app.example.org', 'to [REDACTED]'];

        yield 'encoded and harmless' => ['/a?next=https%3A%2F%2Fapp.example.org%2Fb', '/a?next=https%3A%2F%2Fapp.example.org%2Fb'];
    }
}
