<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Worker;

use Error;
use LogicException;
use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\Worker\FailureDetailsListener;
use Middag\Framework\Bus\Worker\FailureLogger;
use Middag\Framework\Tests\Bus\Command\Fixture\RecordingLogger;
use Middag\Framework\Tests\Bus\Fixture\RecordCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\EventListener\AddErrorDetailsStampListener;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\WrappedExceptionsInterface;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Throwable;

/**
 * @internal
 */
#[CoversClass(FailureDetailsListener::class)]
#[CoversClass(FailureLogger::class)]
final class FailureDetailsListenerTest extends TestCase
{
    #[Test]
    public function itListensWhereSymfonysListenerDoes(): void
    {
        $symfonys = AddErrorDetailsStampListener::getSubscribedEvents()[WorkerMessageFailedEvent::class];
        $method = $symfonys['method'] ?? $symfonys[0];
        $priority = $symfonys['priority'] ?? $symfonys[1];

        // Symfony 8.2 names the method and the priority; the lines before give a list.
        self::assertSame([WorkerMessageFailedEvent::class => [$method, $priority]], FailureDetailsListener::getSubscribedEvents());
    }

    #[Test]
    public function theStampCarriesNoFlattenException(): void
    {
        $stamp = $this->failWith(new Envelope(new RecordCommand('x')), new RuntimeException('raw text', 5))->last(ErrorDetailsStamp::class);

        self::assertInstanceOf(ErrorDetailsStamp::class, $stamp);
        self::assertSame(RuntimeException::class, $stamp->getExceptionClass());
        self::assertSame(5, $stamp->getExceptionCode());
        self::assertStringNotContainsString('raw text', $stamp->getExceptionMessage());
        self::assertNull($stamp->getFlattenException());
    }

    #[Test]
    public function aMessageKeepsItsReferenceWhenItFailsInAnotherWay(): void
    {
        $envelope = $this->failWith(new Envelope(new RecordCommand('x')), new RuntimeException('first'));
        $envelope = $this->failWith($envelope, new RuntimeException('second'));
        self::assertCount(1, $envelope->all(ErrorDetailsStamp::class), 'same class and code');

        $envelope = $this->failWith($envelope, new LogicException('third'));
        $stamps = $envelope->all(ErrorDetailsStamp::class);
        self::assertCount(2, $stamps);
        self::assertSame($stamps[0]->getExceptionMessage(), $stamps[1]->getExceptionMessage());

        $other = $this->failWith(new Envelope(new RecordCommand('y')), new RuntimeException('first'))->last(ErrorDetailsStamp::class);
        self::assertNotSame($stamps[0]->getExceptionMessage(), $other?->getExceptionMessage(), 'another message has its own');
    }

    #[Test]
    public function aStampWrittenBeforeThisListenerGetsAReference(): void
    {
        $envelope = new Envelope(new RecordCommand('x'), [new ErrorDetailsStamp(RuntimeException::class, 0, 'raw text')]);

        self::assertStringStartsWith('message.failed: ', (string) $this->failWith($envelope, new RuntimeException('raw text'))->last(ErrorDetailsStamp::class)?->getExceptionMessage());
    }

    #[Test]
    public function theTextOfAnOlderRowDoesNotTravelToTheNextOne(): void
    {
        $envelope = new Envelope(new RecordCommand('x'), [new ErrorDetailsStamp(RuntimeException::class, 0, 'raw text')]);
        $row = (new CommandSerializer())->encode($this->failWith($envelope, new RuntimeException('raw text')));

        self::assertStringNotContainsString('raw text', json_encode($row, JSON_THROW_ON_ERROR));
        self::assertCount(1, (new CommandSerializer())->decode($row)->all(ErrorDetailsStamp::class));
    }

    #[Test]
    public function aLoggerThatFailsDoesNotStopTheRetry(): void
    {
        $logger = new class extends AbstractLogger {
            public function log($level, string|Stringable $message, array $context = []): void
            {
                throw new RuntimeException('the disk is full');
            }
        };
        $event = new WorkerMessageFailedEvent(new Envelope(new RecordCommand('x')), 'async', new RuntimeException('x'));
        (new FailureDetailsListener($logger))->onMessageFailed($event);

        self::assertCount(1, $event->getEnvelope()->all(ErrorDetailsStamp::class));
    }

    #[Test]
    public function aNestedHandlerFailureAndATextThatIsNotUtf8AreLoggedWhole(): void
    {
        $envelope = new Envelope(new RecordCommand('x'));
        $inner = new HandlerFailedException($envelope, [new RuntimeException('one'), new LogicException("caf\xe9")]);
        $logger = new RecordingLogger();
        $this->failWith($envelope, new HandlerFailedException($envelope, [$inner]), $logger);

        self::assertSame(['one', 'caf?'], array_column($logger->records[0]['context']['exceptions'], 'message'));
        self::assertNotFalse(json_encode($logger->records[0]['context']));
    }

    #[Test]
    public function anApplicationsOwnWrapperKeepsItsTextAndItsCause(): void
    {
        $wrapper = new class('batch failed', 0, new LogicException('root cause')) extends RuntimeException implements WrappedExceptionsInterface {
            public function getWrappedExceptions(?string $class = null, bool $recursive = false): array
            {
                return [new RuntimeException('item 1')];
            }
        };
        $logger = new RecordingLogger();
        $this->failWith(new Envelope(new RecordCommand('x')), $wrapper, $logger);

        self::assertSame(['batch failed', 'item 1', 'root cause'], array_column($logger->records[0]['context']['exceptions'], 'message'));
    }

    #[Test]
    public function everyFailedHandlerAndEveryPreviousExceptionReachesTheLog(): void
    {
        $envelope = new Envelope(new RecordCommand('x'));
        $logger = new RecordingLogger();
        $this->failWith($envelope, new HandlerFailedException($envelope, [
            'one' => new RuntimeException('one token=abc', 0, new Error('below one')),
            'two' => new LogicException('two'),
        ]), $logger);

        self::assertCount(1, $logger->records);
        $exceptions = $logger->records[0]['context']['exceptions'];
        self::assertSame(['one token=[REDACTED]', 'below one', 'two'], array_column($exceptions, 'message'));
        self::assertStringContainsString(self::class . '->' . __FUNCTION__ . '()', implode("\n", $exceptions[0]['trace']));
    }

    #[Test]
    public function theLoggerOfSymfonysListenersLosesTheExceptionAndTheSecrets(): void
    {
        $logger = new RecordingLogger();
        (new FailureLogger($logger))->warning('Error: "{error}"', ['error' => 'password=x at 3', 'exception' => new RuntimeException('raw'), 'retryCount' => 1]);
        (new FailureLogger(null))->warning('dropped');

        self::assertCount(1, $logger->records);
        self::assertSame(['error' => 'password=[REDACTED] at 3', 'retryCount' => 1], $logger->records[0]['context']);
    }

    private function failWith(Envelope $envelope, Throwable $throwable, ?RecordingLogger $logger = null): Envelope
    {
        $event = new WorkerMessageFailedEvent($envelope, 'async', $throwable);
        (new FailureDetailsListener($logger))->onMessageFailed($event);

        return $event->getEnvelope();
    }
}
