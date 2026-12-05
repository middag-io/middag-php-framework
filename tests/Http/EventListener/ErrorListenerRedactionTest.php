<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\EventListener;

use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Logging\FailSafeLogger;
use Middag\Framework\Logging\RedactingLogger;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Stringable;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\HttpFoundation\Request;
use Throwable;

/**
 * The logger Symfony's `ErrorListener` gets in the framework's composition
 * (`HttpKernelFactory::ERROR_LOGGER_ID`, a `FailSafeLogger` over a
 * `RedactingLogger` over the host's PSR-3 logger) hands the host's logger a
 * record with the secrets of the message redacted and a trace without argument
 * values. The host's logger is a plain PSR-3 collector, so nothing of a
 * logging library takes part, and `zend.exception_ignore_args` is off, so the
 * trace has argument values to lose.
 *
 * @internal
 */
#[CoversClass(HttpKernelFactory::class)]
#[CoversClass(RedactingLogger::class)]
#[CoversClass(FailSafeLogger::class)]
final class ErrorListenerRedactionTest extends TestCase
{
    private false|string $ignoreArgs = false;

    protected function setUp(): void
    {
        $this->ignoreArgs = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');
    }

    protected function tearDown(): void
    {
        if ($this->ignoreArgs !== false) {
            ini_set('zend.exception_ignore_args', $this->ignoreArgs);
        }
    }

    #[Test]
    public function aServerErrorReachesTheHostLoggerRedactedAndWithoutArgumentValues(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string, context: array<array-key, mixed>}> */
            public array $records = [];

            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }
        };

        $harness = KernelHarness::create()
            ->route('fail', '/fail', static function (): never {
                self::explode('ARGVAL-one', 'ARGVAL-two');
            })
            ->logger($logger)
            ->build();

        $response = $harness->handleRequest(Request::create('/fail'));

        self::assertSame(500, $response->getStatusCode());
        self::assertCount(1, $logger->records);

        $record = $logger->records[0];
        self::assertStringContainsString('connect failed', $record['message']);
        self::assertStringContainsString('password=[REDACTED]', $record['message']);
        self::assertStringNotContainsString('hunter2', $record['message']);
        self::assertStringNotContainsString('abc.def', $record['message']);

        $exception = $record['context']['exception'] ?? null;
        self::assertInstanceOf(Throwable::class, $exception);

        for ($current = $exception; $current instanceof Throwable; $current = $current->getPrevious()) {
            self::assertStringNotContainsString('ARGVAL', $current->getTraceAsString(), 'the trace carries no argument values');

            foreach ($current->getTrace() as $frame) {
                self::assertArrayNotHasKey('args', $frame);
            }
        }

        self::assertStringNotContainsString('ARGVAL', (string) $exception);
    }

    #[Test]
    public function theLoggerTheHostBindsIsTheInnerOfTheErrorLoggerAndGetsTheLineRedacted(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };

        $harness = KernelHarness::create()
            ->route('fail', '/fail', static function (): never {
                self::explode('a', 'b');
            })
            ->service(LoggerInterface::class, $logger)
            ->build();

        $definition = $harness->container()->getDefinition(HttpKernelFactory::ERROR_LOGGER_ID);
        self::assertSame(FailSafeLogger::class, $definition->getClass());
        $redacting = $definition->getArgument(0);
        self::assertInstanceOf(Definition::class, $redacting);
        self::assertSame(RedactingLogger::class, $redacting->getClass());
        self::assertSame(LoggerInterface::class, (string) $redacting->getArgument(0), 'the host binds only the inner logger');

        self::assertSame(500, $harness->handleRequest(Request::create('/fail'))->getStatusCode());
        self::assertCount(1, $logger->messages);
        self::assertStringContainsString('password=[REDACTED]', $logger->messages[0]);
        self::assertStringNotContainsString('hunter2', $logger->messages[0]);
    }

    private static function explode(string $first, string $second): never
    {
        throw new RuntimeException('connect failed: password=hunter2 token=abc.def (' . strlen($first . $second) . ')');
    }
}
