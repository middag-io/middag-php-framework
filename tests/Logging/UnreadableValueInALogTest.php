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

use JsonSerializable;
use Middag\Framework\Logging\ErrorLogFallbackLogger;
use Middag\Framework\Logging\Formatter\MiddagLineFormatter;
use Middag\Framework\Logging\LoggerFactory;
use Middag\Framework\Logging\NullActorResolver;
use Middag\Framework\Logging\NullOriginResolver;
use Middag\Framework\Logging\RedactingLogger;
use Middag\Framework\Logging\Redactor\DefaultSecretRedactor;
use Middag\Framework\Logging\UnreadableValue;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use RuntimeException;
use stdClass;
use Stringable;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A value that throws while it is written costs its own place in the line, and
 * never the line: the rest is written, and whoever logged gets no exception.
 *
 * @internal
 */
#[CoversClass(UnreadableValue::class)]
#[CoversClass(RedactingLogger::class)]
#[CoversClass(ErrorLogFallbackLogger::class)]
#[CoversClass(MiddagLineFormatter::class)]
final class UnreadableValueInALogTest extends TestCase
{
    private string $directory;

    private string $previousDestination;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/mfw-unreadable-' . bin2hex(random_bytes(4));
        mkdir($this->directory);
        $this->previousDestination = (string) ini_set('error_log', $this->directory . '/line.log');
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->previousDestination);
        (new Filesystem())->remove($this->directory);
    }

    #[Test]
    #[DataProvider('loggers')]
    public function aFieldThatThrowsBecomesAMarkerAndTheLineIsWritten(string $logger): void
    {
        $this->logger($logger)->error('order failed', [
            'order' => 42,
            'cart' => self::failingJson(),
            'nested' => ['customer' => self::failingJson(), 'step' => 'payment'],
            'wrapped' => self::holding(self::failingJson()),
            'last' => 'kept',
        ]);

        $line = $this->written();
        self::assertStringContainsString('order failed', $line);
        self::assertStringContainsString('"order":42', $line);
        self::assertStringContainsString('"cart":"[unreadable]"', $line);
        self::assertStringContainsString('"nested":{"customer":"[unreadable]","step":"payment"}', $line);
        self::assertStringContainsString('"wrapped":"[unreadable]"', $line);
        self::assertStringContainsString('"last":"kept"', $line);
        self::assertStringNotContainsString('value unavailable', $line);
        self::assertSame(1, substr_count($line, 'order failed'), 'The line is written once.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function loggers(): iterable
    {
        yield 'the logger of a channel' => ['channel'];

        yield 'the fallback logger' => ['fallback'];

        yield 'the redacting logger over a Monolog logger of the application' => ['redacting'];
    }

    #[Test]
    public function aPlaceholderWhoseTextThrowsBecomesAMarker(): void
    {
        $this->logger('fallback')->error('order of {customer} failed at {step}', ['customer' => self::failingText(), 'step' => 'payment']);

        self::assertStringContainsString('order of [unreadable] failed at payment', $this->written());
    }

    #[Test]
    #[DataProvider('messageLoggers')]
    public function aMessageWhoseTextThrowsBecomesAMarker(string $logger): void
    {
        $this->logger($logger)->error(self::failingText(), ['order' => 42]);

        $line = $this->written();
        self::assertStringContainsString('[unreadable]', $line);
        self::assertStringContainsString('"order":42', $line);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function messageLoggers(): iterable
    {
        yield 'the fallback logger' => ['fallback'];

        yield 'the redacting logger over a Monolog logger of the application' => ['redacting'];
    }

    /**
     * The failure of the logger itself is not a value: the redacting logger
     * does not write the record a second time, and does not hide it. That is
     * the work of FailSafeLogger.
     */
    #[Test]
    public function aFailureOfTheLoggerItselfIsNotReadAsOneOfAValue(): void
    {
        $inner = new class extends AbstractLogger {
            public int $calls = 0;

            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                ++$this->calls;

                throw new RuntimeException('disk full');
            }
        };

        try {
            (new RedactingLogger($inner, new DefaultSecretRedactor()))->error('order failed', ['order' => new stdClass()]);
            self::fail('The failure of the logger must reach the caller.');
        } catch (RuntimeException $runtimeException) {
            self::assertSame('disk full', $runtimeException->getMessage());
        }

        self::assertSame(1, $inner->calls);
    }

    private function logger(string $name): LoggerInterface
    {
        return match ($name) {
            'channel' => (new LoggerFactory($this->directory, new NullActorResolver(), new NullOriginResolver()))->forChannel(),
            'fallback' => new ErrorLogFallbackLogger(),
            default => new RedactingLogger(
                new Logger('app', [(new StreamHandler($this->directory . '/line.log'))->setFormatter(new LineFormatter())]),
                new DefaultSecretRedactor(),
            ),
        };
    }

    private function written(): string
    {
        $files = [...(glob($this->directory . '/*.log') ?: []), ...(glob($this->directory . '/core/system/*.log') ?: [])];
        self::assertCount(1, $files, 'No line was written.');

        return (string) file_get_contents($files[0]);
    }

    private static function failingJson(): JsonSerializable
    {
        return new class implements JsonSerializable {
            public function jsonSerialize(): never
            {
                throw new RuntimeException('value unavailable');
            }
        };
    }

    private static function failingText(): Stringable
    {
        return new class implements Stringable {
            public function __toString(): string
            {
                throw new RuntimeException('value unavailable');
            }
        };
    }

    private static function holding(object $value): stdClass
    {
        $holder = new stdClass();
        $holder->value = $value;

        return $holder;
    }
}
