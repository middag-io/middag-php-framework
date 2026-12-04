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

use Middag\Framework\Logging\Processor\RedactionProcessor;
use Middag\Framework\Logging\Redactor\DefaultSecretRedactor;
use Middag\Framework\Tests\Http\EventListener\Support\KernelBuilder;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * The logger given to Symfony's `ErrorListener` runs every record through the
 * redaction of `src/Logging` before it reaches a handler, and the trace of a
 * logged exception carries no argument values.
 *
 * The logger is a Monolog logger with the framework's `RedactionProcessor`, which
 * is what the composition decorates the host's logger with. A processor of the
 * test adds `password` and `token` to the context of every record, as a
 * request-bound processor would.
 *
 * @internal
 */
#[CoversNothing]
final class ErrorListenerRedactionTest extends TestCase
{
    #[Test]
    public function aServerErrorReachesTheHandlerRedactedAndWithoutArgumentValues(): void
    {
        $handler = new TestHandler();
        $logger = new Logger('test', [$handler]);
        $logger->pushProcessor(new RedactionProcessor(new DefaultSecretRedactor()));
        // Pushed last, so it runs first: the redaction processor sees its keys.
        $logger->pushProcessor(static fn (LogRecord $record): LogRecord => $record->with(context: $record->context + [
            'password' => 'hunter2',
            'token' => 'abc.def.ghi',
        ]));

        $kernel = (new KernelBuilder())
            ->route('fail', '/fail', static function (): never {
                self::explode('argument-value-SENTINEL', 'another-SECRET-arg');
            })
            ->withErrorPipeline($logger)
            ->build();

        $response = $kernel->handle(Request::create('/fail'), HttpKernelInterface::MAIN_REQUEST, true);

        self::assertSame(500, $response->getStatusCode());
        self::assertCount(1, $handler->getRecords());

        $record = $handler->getRecords()[0];
        self::assertSame('[REDACTED]', $record->context['password']);
        self::assertSame('[REDACTED]', $record->context['token']);

        $line = (new JsonFormatter())->format($record);
        self::assertStringNotContainsString('hunter2', $line);
        self::assertStringNotContainsString('abc.def.ghi', $line);
        self::assertStringNotContainsString('argument-value-SENTINEL', $line, 'the trace carries no argument values');
        self::assertStringNotContainsString('another-SECRET-arg', $line);
    }

    private static function explode(string $first, string $second): never
    {
        throw new RuntimeException('boom ' . strlen($first . $second));
    }
}
