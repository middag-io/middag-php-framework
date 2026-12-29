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

use DateTimeImmutable;
use Middag\Framework\Logging\Formatter\MiddagLineFormatter;
use Middag\Framework\Logging\LoggerFactory;
use Middag\Framework\Logging\LogTrace;
use Middag\Framework\Logging\NullActorResolver;
use Middag\Framework\Logging\NullOriginResolver;
use Middag\Framework\Logging\Processor\TraceProcessor;
use Middag\Framework\Logging\TraceLogger;
use Middag\Framework\Observability\RequestId;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * What every line carries besides what the code wrote, and that the beginning of
 * the line does not change for who reads it with a fixed pattern.
 *
 * @internal
 */
#[CoversClass(LogTrace::class)]
#[CoversClass(TraceLogger::class)]
#[CoversClass(TraceProcessor::class)]
#[CoversClass(MiddagLineFormatter::class)]
#[CoversClass(LoggerFactory::class)]
final class LogTraceTest extends TestCase
{
    /** The pattern of a tool that reads the lines of a channel. */
    private const string READER = '/^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\] \[([^\]]+)\] \[([^\]]+)\] (\w+): (.+?)(?:\s+(\{.*\}))?\s*$/';

    /**
     * @param array<string, mixed> $context
     */
    #[Test]
    #[DataProvider('records')]
    public function theLineIsTheOneOfBeforeAndTheTraceComesAtItsEnd(string $message, array $context, string $before): void
    {
        $record = new LogRecord(new DateTimeImmutable('2026-07-08 09:30:00'), 'orders/system', Level::Info, $message, $context, ['origin' => 'cli', 'actor' => 'user:42']);
        $formatter = new MiddagLineFormatter();

        self::assertSame($before . "\n", $formatter->format($record), 'the line with no trace');

        $line = $formatter->format((new TraceProcessor($this->trace('r-1')))($record));

        self::assertSame($before . ' {"requestId":"r-1","version":"1.4.0","environment":"staging","event":"' . ($message === 'order_created' ? $message : 'library_message') . "\"}\n", $line);
        self::assertSame(1, preg_match(self::READER, $line, $read));
        self::assertSame(['2026-07-08 09:30:00', 'cli', 'user:42', 'INFO', substr($before, 44)], array_slice($read, 1, 5));
        self::assertSame('r-1', json_decode($read[6], true, 512, JSON_THROW_ON_ERROR)['requestId']);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function records(): iterable
    {
        yield 'a name' => ['order_created', [], '[2026-07-08 09:30:00] [cli] [user:42] INFO: order_created'];

        yield 'a sentence with fields' => ['order kept', ['orderId' => 'o-9'], '[2026-07-08 09:30:00] [cli] [user:42] INFO: order kept{"orderId":"o-9"}'];
    }

    #[Test]
    public function aChannelWritesTheTraceOnlyWhenItHasOne(): void
    {
        $dir = sys_get_temp_dir() . '/middag_trace_' . bin2hex(random_bytes(6));

        try {
            (new LoggerFactory($dir, new NullActorResolver(), new NullOriginResolver()))->forChannel('orders')->info('order_created');
            (new LoggerFactory($dir, new NullActorResolver(), new NullOriginResolver(), trace: $this->trace('r-1')))->forChannel('billing')->info('order_created', ['password' => 'x']);

            self::assertStringEndsWith("INFO: order_created\n", $this->read($dir . '/orders'));
            self::assertStringEndsWith('INFO: order_created{"password":"[REDACTED]"} {"requestId":"r-1","version":"1.4.0","environment":"staging","event":"order_created"}' . "\n", $this->read($dir . '/billing'));
        } finally {
            (new Filesystem())->remove($dir);
        }
    }

    #[Test]
    public function aFieldWithANameOfTheTraceLeavesTheLine(): void
    {
        $handler = new TestHandler();
        $logger = new TraceLogger(new Logger('app', [$handler]), $this->trace('r-1'));

        $fields = ['level' => 'info', 'event' => 'other', 'requestId' => 'r-9', 'version' => '9', 'environment' => 'production', 'orderId' => 'o-1'];
        $logger->warning('order_created', $fields + ['_trace' => 'x']);
        $logger->warning('The order was created', ['event' => 'order_created', 'orderId' => 'o-1']);

        $record = $handler->getRecords()[0];
        self::assertSame(Level::Warning, $record->level);
        self::assertSame('order_created', $record->message);
        self::assertSame(['event' => 'other', 'orderId' => 'o-1', '_trace' => ['requestId' => 'r-1', 'version' => '1.4.0', 'environment' => 'staging', 'event' => 'order_created']], $record->context);
        self::assertSame(['orderId', '_trace'], array_keys($handler->getRecords()[1]->context), 'the event is in the trace');
    }

    #[Test]
    public function eachLineHasTheIdOfItsMoment(): void
    {
        $id = new RequestId();
        $trace = new LogTrace($id);

        self::assertSame(['requestId' => null, 'version' => 'unknown', 'environment' => 'unknown', 'event' => 'order_created'], $trace->of('order_created'));

        $id->set('r-1', 'x-9');
        self::assertSame(['r-1', 'x-9'], [$trace->of('a')['requestId'], $trace->of('a')['externalRequestId'] ?? null]);

        $id->set('r-2');
        self::assertSame('r-2', $trace->of('a')['requestId']);
        self::assertArrayNotHasKey('externalRequestId', $trace->of('a'));
    }

    /**
     * @param array<string, mixed> $context
     */
    #[Test]
    #[DataProvider('events')]
    public function theEventIsAFixedName(string $message, array $context, string $event): void
    {
        self::assertSame($event, $this->trace('r-1')->of($message, $context)['event']);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function events(): iterable
    {
        yield 'the message' => ['order_created', ['event' => 'other'], 'order_created'];

        yield 'the field beside a sentence' => ['The order was created', ['event' => 'order_created'], 'order_created'];

        yield 'a sentence' => ['The order was created', [], 'library_message'];

        yield 'a value is never an event' => ['order 42 of ana@example.org', ['event' => 'order 42'], 'library_message'];

        yield 'a field that is no text' => ['The order was created', ['event' => ['order_created']], 'library_message'];
    }

    private function trace(string $id): LogTrace
    {
        $requestId = new RequestId();
        $requestId->set($id);

        return new LogTrace($requestId, '1.4.0', 'staging');
    }

    private function read(string $dir): string
    {
        $files = glob($dir . '/system/*.log') ?: [];
        self::assertCount(1, $files);

        return (string) file_get_contents($files[0]);
    }
}
