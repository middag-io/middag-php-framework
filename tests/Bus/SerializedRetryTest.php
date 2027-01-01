<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus;

use Doctrine\DBAL\Connection as DbalConnection;
use Doctrine\DBAL\DriverManager;
use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\Context\UserContextStamp;
use Middag\Framework\Bus\Contract\UserContextResolverInterface;
use Middag\Framework\Bus\DependencyInjection\MessengerConsoleCommands;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Bus\Transport\DoctrineTransportFactory;
use Middag\Framework\Tests\Bus\Command\Fixture\RecordingLogger;
use Middag\Framework\Tests\Bus\Fixture\UserContext\SettableUserContextResolver;
use Middag\Framework\Tests\Bus\Serializer\Fixture\FirstOfTwoHandler;
use Middag\Framework\Tests\Bus\Serializer\Fixture\FlakyHandler;
use Middag\Framework\Tests\Bus\Serializer\Fixture\FollowingCommand;
use Middag\Framework\Tests\Bus\Serializer\Fixture\FollowingHandler;
use Middag\Framework\Tests\Bus\Serializer\Fixture\FollowUpCommand;
use Middag\Framework\Tests\Bus\Serializer\Fixture\GadgetStamp;
use Middag\Framework\Tests\Bus\Serializer\Fixture\RecordingSerializer;
use Middag\Framework\Tests\Bus\Serializer\Fixture\RetryCommand;
use Middag\Framework\Tests\Bus\Serializer\Fixture\SecondOfTwoHandler;
use Middag\Framework\Tests\Bus\Serializer\Fixture\SecretiveHandler;
use Middag\Framework\Tests\Bus\Serializer\Fixture\SerializerProbe;
use Middag\Framework\Tests\Bus\Support\BusContainer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;

/**
 * Retry and failure over a transport that stores the message through
 * {@see CommandSerializer} (the Doctrine transport over SQLite, with a serializer that records), driven by a real
 * Symfony `Worker`: the attempt count lives in the stamps the serializer
 * carries, so it must survive the round trip (FW-008, Serialization).
 *
 * @internal
 */
#[CoversClass(CommandSerializer::class)]
final class SerializedRetryTest extends TestCase
{
    private const int DELAY_MS = 5;

    protected function setUp(): void
    {
        if (!DoctrineTransportFactory::isAvailable()) {
            self::markTestSkipped((string) DoctrineTransportFactory::missingReason());
        }

        FlakyHandler::$failuresLeft = 0;
        FlakyHandler::$calls = 0;
        FollowingHandler::$failuresLeft = 0;
        FirstOfTwoHandler::$calls = 0;

        SecondOfTwoHandler::$failuresLeft = 1;
        SecondOfTwoHandler::$calls = 0;
        SerializerProbe::reset();
    }

    #[Test]
    public function aHandlerThatFailsTwiceIsRetriedWithTheDelayAndRedeliveryStampsKept(): void
    {
        FlakyHandler::$failuresLeft = 2;
        $container = $this->container([FlakyHandler::class], maxRetries: 3);

        $container->get('messenger.bus.default')->dispatch(new RetryCommand('x'));
        $this->drainUntilQuiet($container);

        self::assertSame(3, FlakyHandler::$calls, 'two failures, then the third attempt succeeds');

        $written = $this->recorder($container, 'async')->written;

        self::assertCount(3, $written, 'the dispatch and the two retries');
        self::assertArrayNotHasKey('X-Message-Stamp-redelivery', $written[0]['headers']);

        foreach ([1, 2] as $retry) {
            $envelope = $this->decode($written[$retry]);

            $redelivery = $envelope->last(RedeliveryStamp::class);
            self::assertInstanceOf(RedeliveryStamp::class, $redelivery);
            self::assertSame($retry, $redelivery->getRetryCount(), 'the attempt count survives the serialized transport');

            $delay = $envelope->last(DelayStamp::class);
            self::assertInstanceOf(DelayStamp::class, $delay);
            self::assertSame(self::DELAY_MS, $delay->getDelay(), 'the multiplier is 1, so the delay is the same');
        }

        // The receiver read the redelivered row back with the count it was written with.
        $received = array_map(
            static fn (Envelope $envelope): ?int => $envelope->last(RedeliveryStamp::class)?->getRetryCount(),
            $this->recorder($container, 'async')->read,
        );

        self::assertSame([null, 1, 2], $received);
        self::assertSame([], $this->recorder($container, 'failed')->written, 'a message that succeeds is not failed');
    }

    #[Test]
    public function afterMaxRetriesTheMessageReachesTheFailureTransportWithErrorDetails(): void
    {
        FlakyHandler::$failuresLeft = PHP_INT_MAX;
        $container = $this->container([FlakyHandler::class], maxRetries: 2);

        $container->get('messenger.bus.default')->dispatch(new RetryCommand('x'));
        $this->drainUntilQuiet($container);

        self::assertSame(3, FlakyHandler::$calls, 'the first attempt and max_retries redeliveries');

        $written = $this->recorder($container, 'failed')->written;

        self::assertCount(1, $written);

        $failed = $this->decode($written[0]);

        $details = $failed->last(ErrorDetailsStamp::class);
        self::assertInstanceOf(ErrorDetailsStamp::class, $details);
        self::assertMatchesRegularExpression('/^message\.failed: The message failed\. The detail is in the log, under the reference [0-9a-f]{12}\.$/D', $details->getExceptionMessage(), 'the text of the exception stays out of the row');
        self::assertSame(7, $details->getExceptionCode());
        self::assertNull($details->getFlattenException(), 'no trace is stored');

        self::assertSame('async', $failed->last(SentToFailureTransportStamp::class)?->getOriginalReceiverName());
        self::assertSame(0, $failed->last(RedeliveryStamp::class)?->getRetryCount(), 'the failure listener resets the count for messenger:failed:retry');
        self::assertSame(0, $failed->last(DelayStamp::class)?->getDelay());
        self::assertInstanceOf(RetryCommand::class, $failed->getMessage());
        self::assertStringNotContainsString('trace', json_encode($written[0]) ?: '');
    }

    /**
     * The text of an exception reaches no queue row and no screen, and an
     * operator goes from the row to the log by the reference.
     */
    #[Test]
    public function theTextOfAnExceptionStaysInTheLogWithItsSecretsRemoved(): void
    {
        $logger = new RecordingLogger();
        $container = $this->container([SecretiveHandler::class], maxRetries: 1, logger: $logger);

        $container->set(LoggerInterface::class, $logger);
        $container->get('messenger.bus.default')->dispatch(new RetryCommand('x'));
        $this->drainUntilQuiet($container);

        $async = $this->recorder($container, 'async')->written;
        $failed = $this->recorder($container, 'failed')->written;
        self::assertCount(2, $async, 'the dispatch and one retry');
        self::assertCount(1, $failed);

        $rows = json_encode([$async, $failed], JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString(SecretiveHandler::MARKER, $rows);
        self::assertStringNotContainsString('the provider refused', $rows);

        $stamps = $this->decode($failed[0])->all(ErrorDetailsStamp::class);
        self::assertCount(1, $stamps, 'the second attempt fails the same way and adds nothing');
        self::assertSame(RuntimeException::class, $stamps[0]->getExceptionClass());
        self::assertSame(7, $stamps[0]->getExceptionCode());

        $show = $container->get(MessengerConsoleCommands::FAILED_SHOW);
        self::assertInstanceOf(Command::class, $show);
        $tester = new CommandTester($show);
        $tester->execute([]);
        self::assertStringNotContainsString(SecretiveHandler::MARKER, $tester->getDisplay());

        $log = print_r($logger->records, true);
        self::assertStringNotContainsString(SecretiveHandler::MARKER, $log);
        self::assertStringContainsString('the provider refused password=[REDACTED] for client 42', $log);
        self::assertStringContainsString('https://[REDACTED]@api.example.org/v1 answered', $log);

        self::assertSame(1, preg_match('/reference ([0-9a-f]{12})\.$/D', $stamps[0]->getExceptionMessage(), $match));
        self::assertSame(2, substr_count($log, '[reference] => ' . $match[1]), 'both attempts are under one reference');
    }

    #[Test]
    public function aStampOutsideTheListIsStillRefusedOnTheSerializedTransport(): void
    {
        $container = $this->container([FlakyHandler::class], maxRetries: 1);

        $stamp = new GadgetStamp('payload');
        SerializerProbe::reset();

        $container->get('messenger.bus.default')->dispatch(new RetryCommand('x'), [$stamp]);

        $written = $this->recorder($container, 'async')->written;

        self::assertCount(1, $written);
        self::assertSame(['type', 'X-Message-Stamp-bus-name', 'X-Message-Stamp-first-dispatch'], array_keys($written[0]['headers']), 'the stamp was not written');

        $this->drainUntilQuiet($container);

        foreach ($this->recorder($container, 'async')->read as $envelope) {
            self::assertCount(0, $envelope->all(GadgetStamp::class), 'the stamp did not survive the serialized transport');
        }

        self::assertSame([], SerializerProbe::$events, 'no stamp class was instantiated');
    }

    #[Test]
    public function aMessageWithTwoHandlersWhoseSecondFailsDoesNotRunTheFirstAgain(): void
    {
        $container = $this->container([FirstOfTwoHandler::class, SecondOfTwoHandler::class], maxRetries: 3);

        $container->get('messenger.bus.default')->dispatch(new RetryCommand('x'));
        $this->drainUntilQuiet($container);

        self::assertSame(1, FirstOfTwoHandler::$calls, 'the handler that succeeded is not repeated by the retry');
        self::assertSame(2, SecondOfTwoHandler::$calls, 'the failing one is retried once and then succeeds');

        $written = $this->recorder($container, 'async')->written;

        self::assertCount(2, $written, 'the dispatch and one retry');

        $handled = $this->decode($written[1])->all(HandledStamp::class);

        self::assertCount(1, $handled, 'the retry carries the name of the handler that already ran');
        self::assertStringStartsWith(FirstOfTwoHandler::class, $handled[0]->getHandlerName());
        self::assertNull($handled[0]->getResult());
    }

    #[Test]
    public function anUndecodableRowReachesTheFailureTransportWithItsOriginalBodyAndType(): void
    {
        if (!property_exists(MessageDecodingFailedException::class, 'encodedEnvelope')) {
            self::markTestSkipped('symfony/messenger 8.1 wraps a decode failure in an envelope; 7.4 rejects the row and rethrows (FW-008, Serialization).');
        }

        $container = $this->container([FlakyHandler::class], maxRetries: 3);
        $row = [
            'body' => '{"value":"cannot be rebuilt"',
            'headers' => ['type' => RetryCommand::class, 'Content-Type' => 'application/json'],
        ];
        $receiver = new class($this->wrapFailure($row)) implements ReceiverInterface {
            private bool $yielded = false;

            public function __construct(private readonly Envelope $envelope) {}

            public function get(): iterable
            {
                if ($this->yielded) {
                    return [];
                }

                $this->yielded = true;

                return [$this->envelope];
            }

            public function ack(Envelope $envelope): void {}

            public function reject(Envelope $envelope): void {}
        };

        BusContainer::drain($container, ['async' => $receiver]);

        $written = $this->recorder($container, 'failed')->written;

        self::assertCount(1, $written, 'an unrecoverable row goes to the failure transport, not through the retry');
        self::assertSame($row['body'], $written[0]['body'], 'the original body is re-emitted as it was read');
        self::assertSame(RetryCommand::class, $written[0]['headers']['type']);
        self::assertSame(0, FlakyHandler::$calls, 'the handler never saw it');
    }

    /**
     * The row comes back from the table on each round, as in a running worker:
     * a retry that lost its count would never end.
     */
    #[Test]
    public function anUndecodableRowOfTheTableStopsBeingRetried(): void
    {
        if (!property_exists(MessageDecodingFailedException::class, 'encodedEnvelope')) {
            self::markTestSkipped('symfony/messenger 8.1 wraps a decode failure in an envelope; 7.4 rejects the row and rethrows (FW-008, Serialization).');
        }

        $container = $this->container([FlakyHandler::class], maxRetries: 2);
        $container->get('messenger.bus.default')->dispatch(new RetryCommand('x'));

        $database = $container->get(DbalConnection::class);
        self::assertSame(1, (int) $database->executeStatement('UPDATE queue SET body = ?', ['{"value":"cannot be rebuilt"']));

        // The first try and the two retries, with a round to spare for a delay
        // the table counts in whole seconds.
        for ($round = 0; $round < 40 && $this->queued($container) > 0; ++$round) {
            BusContainer::drain($container, ['async' => $container->get('messenger.transport.async')]);
            usleep(100_000);
        }

        self::assertSame(0, $this->queued($container), 'the row left the queue');
        self::assertSame(['{"value":"cannot be rebuilt"'], $database->fetchFirstColumn('SELECT body FROM failed'));
        self::assertSame(0, FlakyHandler::$calls, 'the handler never saw it');
    }

    #[Test]
    public function theRetriesAndTheFailureTransportKeepTheUserOfTheFirstDispatch(): void
    {
        FlakyHandler::$failuresLeft = PHP_INT_MAX;
        $container = $this->container([FlakyHandler::class], maxRetries: 2, userContext: true);

        $container->get('messenger.bus.default')->dispatch(new RetryCommand('x'));
        $this->resolver($container)->userId = 99;
        $this->drainUntilQuiet($container);

        $written = [...$this->recorder($container, 'async')->written, ...$this->recorder($container, 'failed')->written];

        self::assertCount(4, $written, 'the dispatch, two retries and the failure transport');

        foreach ($written as $row) {
            $stamps = $this->decode($row)->all(UserContextStamp::class);
            self::assertCount(1, $stamps, 'a retry or a failure adds no second stamp');
            self::assertSame(42, $stamps[0]->getUserId(), 'a retry or a failure is sent outside the bus and keeps the original user');
        }

        self::assertSame(1, $this->resolver($container)->calls, 'only the first dispatch asks the resolver');
    }

    #[Test]
    public function failedRetryHandlesAsTheOriginalUserAndItsFollowUpInheritsIt(): void
    {
        FollowingHandler::$failuresLeft = PHP_INT_MAX;
        $container = $this->container([FollowingHandler::class], maxRetries: 0, userContext: true);

        $container->get('messenger.bus.default')->dispatch(new FollowingCommand('x'));
        $this->resolver($container)->userId = 99;
        $this->drainUntilQuiet($container);
        self::assertCount(1, $this->recorder($container, 'failed')->written);

        FollowingHandler::$failuresLeft = 0;
        $retry = $container->get(MessengerConsoleCommands::FAILED_RETRY);
        self::assertInstanceOf(Command::class, $retry);
        $tester = new CommandTester($retry);
        $tester->execute(['--force' => true]);

        $followUps = array_values(array_filter(
            array_map(fn (array $row): Envelope => $this->decode($row), $this->recorder($container, 'async')->written),
            static fn (Envelope $envelope): bool => $envelope->getMessage() instanceof FollowUpCommand,
        ));

        self::assertCount(1, $followUps, $tester->getDisplay());
        self::assertSame(42, $followUps[0]->last(UserContextStamp::class)?->getUserId(), 'messenger:failed:retry dispatches with ReceivedStamp: the follow-up inherits, the resolver is not asked');
        self::assertSame(1, $this->resolver($container)->calls);
    }

    /**
     * The envelope 8.1 builds around a decode failure (`wrap()` only exists there).
     *
     * @param array<string, mixed> $row
     */
    private function wrapFailure(array $row): Envelope
    {
        $envelope = [MessageDecodingFailedException::class, 'wrap']($row, 'undecodable');
        \assert($envelope instanceof Envelope);

        return $envelope->with(new ReceivedStamp('async'));
    }

    private function resolver(ContainerBuilder $container): SettableUserContextResolver
    {
        $resolver = $container->get(UserContextResolverInterface::class);
        self::assertInstanceOf(SettableUserContextResolver::class, $resolver);

        return $resolver;
    }

    /**
     * @param list<class-string> $handlers
     */
    private function container(array $handlers, int $maxRetries, bool $userContext = false, ?LoggerInterface $logger = null): ContainerBuilder
    {
        return BusContainer::build(
            $handlers,
            new MessengerOptions(
                transports: [
                    'async' => new TransportOptions(
                        'doctrine://default?table_name=queue',
                        serializer: 'test.serializer.async',
                        retryStrategy: ['max_retries' => $maxRetries, 'delay' => self::DELAY_MS, 'multiplier' => 1, 'max_delay' => 0, 'jitter' => 0.0],
                    ),
                    'failed' => new TransportOptions('doctrine://default?table_name=failed', serializer: 'test.serializer.failed'),
                ],
                failureTransport: 'failed',
                routing: [RetryCommand::class => ['async'], FollowingCommand::class => ['async'], FollowUpCommand::class => ['async']],
            ),
            static function (ContainerBuilder $container) use ($userContext, $logger): void {
                if ($logger instanceof LoggerInterface) {
                    $container->register(LoggerInterface::class, LoggerInterface::class)->setSynthetic(true)->setPublic(true);
                    $container->getDefinition(MessengerConsoleCommands::FAILED_SHOW)->setPublic(true);
                }

                if ($userContext) {
                    $container->register(UserContextResolverInterface::class, SettableUserContextResolver::class)
                        ->setProperty('userId', 42)
                        ->setPublic(true);
                    $container->getDefinition(MessengerConsoleCommands::FAILED_RETRY)->setPublic(true);
                }

                $container->register(DbalConnection::class, DbalConnection::class)
                    ->setFactory([DriverManager::class, 'getConnection'])
                    ->setArguments([['driver' => 'pdo_sqlite', 'memory' => true]])
                    ->setPublic(true);

                foreach (['async', 'failed'] as $name) {
                    $container->register('test.serializer.' . $name, RecordingSerializer::class)->setPublic(true);
                }
            },
        );
    }

    private function recorder(ContainerBuilder $container, string $transport): RecordingSerializer
    {
        $serializer = $container->get('test.serializer.' . $transport);
        self::assertInstanceOf(RecordingSerializer::class, $serializer);

        return $serializer;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function decode(array $row): Envelope
    {
        return (new CommandSerializer())->decode($row);
    }

    /**
     * Drains the async transport again and again until a round finds nothing
     * left in the table: a retried message is delayed (the Doctrine transport
     * counts availability in whole seconds), so one drain can stop idle while it
     * is not due yet.
     */
    private function drainUntilQuiet(ContainerBuilder $container): void
    {
        $async = $container->get('messenger.transport.async');

        for ($round = 0; $round < 100; ++$round) {
            BusContainer::drain($container, ['async' => $async]);

            usleep(100_000);

            if (0 === $this->queued($container)) {
                return;
            }
        }

        self::fail('The queue did not empty: ' . json_encode($container->get(DbalConnection::class)->fetchAllAssociative('SELECT * FROM queue')));
    }

    private function queued(ContainerBuilder $container): int
    {
        return (int) $container->get(DbalConnection::class)->fetchOne('SELECT COUNT(*) FROM queue');
    }
}
