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
    public function anExceptionOfTheWrappedLoggerIsSwallowed(): void
    {
        (new FailSafeLogger($this->throwing(new RuntimeException('disk full'))))->error('line');

        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function anErrorOfTheWrappedLoggerIsSwallowed(): void
    {
        (new FailSafeLogger($this->throwing(new Error('handler bug'))))->critical('line');

        $this->expectNotToPerformAssertions();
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
