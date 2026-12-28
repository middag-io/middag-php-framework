<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus;

use InvalidArgumentException;
use Middag\Framework\Bus\DependencyInjection\MessengerConfigurator;
use Middag\Framework\Bus\DependencyInjection\MessengerDefinitions;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Bus\Worker\ListedWaitsRetryStrategy;
use Middag\Framework\Tests\Bus\Support\BusContainer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Retry\RetryStrategyInterface;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

/**
 * The waits between tries: 30 seconds, 2 minutes and 10 minutes, with a random
 * part, in the container and in {@see TransportOptions::defaultRetryStrategy()}.
 * A transport that names a wait keeps Symfony's strategy and its defaults.
 *
 * @internal
 */
#[CoversClass(ListedWaitsRetryStrategy::class)]
#[CoversClass(MessengerConfigurator::class)]
#[CoversClass(TransportOptions::class)]
final class RetryDefaultsTest extends TestCase
{
    /**
     * @param null|array<string, float|int> $options
     */
    #[Test]
    #[DataProvider('withoutAWait')]
    public function aTransportThatNamesNoWaitUsesTheThreeOfTheFramework(?array $options, int $retries): void
    {
        $this->assertTheThreeWaits($this->configured($options), $retries);
    }

    /**
     * @return iterable<string, array{null|array<string, float|int>, int}>
     */
    public static function withoutAWait(): iterable
    {
        yield 'nothing' => [null, 3];

        yield 'only how many times' => [['max_retries' => 9], 9];
    }

    #[Test]
    public function theStrategyOfCodeWithNoContainerIsTheSame(): void
    {
        $this->assertTheThreeWaits(TransportOptions::defaultRetryStrategy(), 3);
    }

    #[Test]
    public function theRandomPartVariesAndCanBeTurnedOff(): void
    {
        $waits = array_unique(array_map(static fn (): int => TransportOptions::defaultRetryStrategy()->getWaitingTime(new Envelope(new stdClass())), range(1, 50)));
        self::assertGreaterThan(1, count($waits));

        self::assertSame(30_000, $this->configured(['jitter' => 0])->getWaitingTime(new Envelope(new stdClass())));
    }

    /**
     * @param array<string, float|int> $options
     */
    #[Test]
    #[DataProvider('withAWait')]
    public function aTransportThatNamesAWaitDoesNotChange(array $options, int $second): void
    {
        self::assertSame($second, $this->configured($options + ['jitter' => 0])->getWaitingTime(new Envelope(new stdClass(), [new RedeliveryStamp(1)])));
    }

    /**
     * @return iterable<string, array{array<string, float|int>, int}>
     */
    public static function withAWait(): iterable
    {
        yield 'the first wait' => [['delay' => 200], 400];

        yield 'the multiplier' => [['multiplier' => 3], 3_000];

        yield 'the longest wait' => [['max_delay' => 1_500], 1_500];
    }

    #[Test]
    public function aListWithNoWaitIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ListedWaitsRetryStrategy([]);
    }

    #[Test]
    public function aRandomPartAboveTheWaitIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ListedWaitsRetryStrategy(jitter: 1.5);
    }

    private function assertTheThreeWaits(RetryStrategyInterface $strategy, int $retries): void
    {
        foreach ([30_000, 120_000, 600_000, 600_000] as $failures => $wait) {
            $envelope = new Envelope(new stdClass(), [new RedeliveryStamp($failures)]);
            $waiting = $strategy->getWaitingTime($envelope);

            self::assertGreaterThanOrEqual($wait, $waiting);
            self::assertLessThanOrEqual((int) ($wait * 1.2), $waiting);
            self::assertSame($failures < $retries, $strategy->isRetryable($envelope));
        }
    }

    /**
     * @param null|array<string, float|int> $options
     */
    private function configured(?array $options): RetryStrategyInterface
    {
        $container = BusContainer::build([], new MessengerOptions(
            transports: ['async' => new TransportOptions('in-memory://', retryStrategy: $options), 'failed' => new TransportOptions('in-memory://')],
            failureTransport: 'failed',
        ), static function (ContainerBuilder $container): void {
            $container->getDefinition(MessengerDefinitions::RETRY_STRATEGY_LOCATOR)->setPublic(true);
        });

        $strategy = $container->get(MessengerDefinitions::RETRY_STRATEGY_LOCATOR)->get('async');
        self::assertInstanceOf(RetryStrategyInterface::class, $strategy);

        return $strategy;
    }
}
