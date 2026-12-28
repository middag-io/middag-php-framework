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

use Error;
use Middag\Framework\Logging\FailSafeLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Throwable;

/**
 * @internal
 */
#[CoversClass(FailSafeLogger::class)]
final class FailSafeLoggerTest extends TestCase
{
    #[Test]
    public function aRecordReachesTheWrappedLoggerUnchanged(): void
    {
        $inner = new class extends AbstractLogger {
            /** @var list<array{mixed, string, array<array-key, mixed>}> */
            public array $records = [];

            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string) $message, $context];
            }
        };

        (new FailSafeLogger($inner))->warning('line', ['a' => 1]);

        self::assertSame([['warning', 'line', ['a' => 1]]], $inner->records);
    }

    #[Test]
    #[DataProvider('failures')]
    public function aFailureOfTheWrappedLoggerLeavesAShortLineAndNoText(Throwable $failure): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'mfw-failsafe');
        $previous = (string) ini_set('error_log', $file);

        try {
            (new FailSafeLogger($this->throwing($failure)))->error('login of ana@example.org', ['password' => 'hunter2']);
            $written = (string) file_get_contents($file);
        } finally {
            ini_set('error_log', $previous);
            unlink($file);
        }

        self::assertStringEndsWith('[log] A line of level "error" was not written: ' . $failure::class . '.' . PHP_EOL, $written);
        self::assertSame(1, substr_count($written, PHP_EOL));
    }

    /**
     * @return iterable<string, array{Throwable}>
     */
    public static function failures(): iterable
    {
        yield 'an exception' => [new RuntimeException('disk full at token=abc123')];

        yield 'an error' => [new Error('handler bug')];
    }

    private function throwing(Throwable $throwable): AbstractLogger
    {
        return new class($throwable) extends AbstractLogger {
            public function __construct(private readonly Throwable $throwable) {}

            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                throw $this->throwable;
            }
        };
    }
}
