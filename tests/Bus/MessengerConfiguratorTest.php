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

use LogicException;
use Middag\Framework\Bus\DependencyInjection\BusOptions;
use Middag\Framework\Bus\DependencyInjection\MessengerConfigurator;
use Middag\Framework\Bus\DependencyInjection\MessengerDefinitions;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Tests\Bus\Fixture\HandlerLog;
use Middag\Framework\Tests\Bus\Fixture\Handlers\InvokeHandler;
use Middag\Framework\Tests\Bus\Fixture\ProbeMiddleware;
use Middag\Framework\Tests\Bus\Fixture\RecordCommand;
use Middag\Framework\Tests\Bus\Support\BusContainer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\ClockInterface as SymfonyClockInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\FailedMessageProcessingMiddleware;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;

/**
 * `MessengerConfigurator::configure()` is what FrameworkBundle's
 * `registerMessengerConfiguration()` does with the config tree, as plain code
 * (FW-008, Definitions that mirror FrameworkBundle).
 *
 * @internal
 */
#[CoversClass(MessengerConfigurator::class)]
final class MessengerConfiguratorTest extends TestCase
{
    protected function setUp(): void
    {
        HandlerLog::reset();
        ProbeMiddleware::$runs = 0;
    }

    #[Test]
    public function anAdapterMiddlewareInsertedBeforeMessengerPassJoinsTheStack(): void
    {
        $container = BusContainer::build([InvokeHandler::class], null, static function (ContainerBuilder $container): void {
            $container->register('messenger.middleware.adapter_probe', ProbeMiddleware::class);

            $middleware = $container->getParameter('messenger.bus.default.middleware');
            $position = array_search('failed_message_processing_middleware', array_column($middleware, 'id'), true);
            array_splice($middleware, $position + 1, 0, [['id' => 'adapter_probe']]);
            $container->setParameter('messenger.bus.default.middleware', $middleware);
        });
        $bus = $container->get('messenger.bus.default');

        $stack = BusContainer::stack($bus);
        $position = array_search(ProbeMiddleware::class, $stack, true);

        self::assertIsInt($position, 'the adapter middleware is in the stack');
        self::assertSame(FailedMessageProcessingMiddleware::class, $stack[$position - 1]);
        self::assertSame(SendMessageMiddleware::class, $stack[$position + 1]);

        $bus->dispatch(new RecordCommand('a'));

        self::assertSame(1, ProbeMiddleware::$runs, 'it runs on a dispatch');
        self::assertSame(['invoke:a'], HandlerLog::$calls);
    }

    #[Test]
    public function aMiddlewareInsertedAfterMessengerPassIsNotInTheStack(): void
    {
        // The parameter is consumed by MessengerPass: this is why the extension
        // point is "before MessengerPass runs".
        $container = BusContainer::builder();

        self::assertTrue($container->hasParameter('messenger.bus.default.middleware'));

        $container->compile();

        self::assertFalse($container->getParameterBag()->has('messenger.bus.default.middleware'), 'MessengerPass removed it');
    }

    #[Test]
    public function theDefaultBusAndItsAliasesAreRegistered(): void
    {
        $container = BusContainer::builder();

        self::assertTrue($container->getDefinition('messenger.bus.default')->hasTag('messenger.bus'));
        self::assertSame('messenger.bus.default', (string) $container->getAlias('messenger.default_bus'));
        self::assertSame('messenger.bus.default', (string) $container->getAlias(MessageBusInterface::class));
    }

    #[Test]
    public function aTransportIsBuiltByTheFactoryAndTaggedAsReceiver(): void
    {
        $container = BusContainer::builder([], $this->options());

        $definition = $container->getDefinition('messenger.transport.async');

        self::assertEquals([new Reference('messenger.transport_factory'), 'createTransport'], $definition->getFactory());
        self::assertSame('in-memory://', $definition->getArgument(0));
        self::assertSame(['transport_name' => 'async'], $definition->getArgument(1));
        self::assertSame('messenger.default_serializer', (string) $definition->getArgument(2));
        self::assertSame([['alias' => 'async', 'is_failure_transport' => false]], $definition->getTag('messenger.receiver'));
        self::assertSame([['alias' => 'failed', 'is_failure_transport' => true]], $container->getDefinition('messenger.transport.failed')->getTag('messenger.receiver'));
    }

    #[Test]
    public function aSyncTransportIsNotConsumable(): void
    {
        $container = BusContainer::builder([], new MessengerOptions(transports: ['inline' => new TransportOptions('sync://')]));

        self::assertFalse($container->getDefinition('messenger.transport.inline')->getTag('messenger.receiver')[0]['is_consumable']);
    }

    #[Test]
    public function aTransportThatNamesAWaitGetsAMultiplierRetryStrategyWithSymfonysDefaults(): void
    {
        $container = BusContainer::builder([], new MessengerOptions(transports: ['async' => new TransportOptions('in-memory://', retryStrategy: ['delay' => 1000])]));

        $strategy = $container->getDefinition('messenger.retry.multiplier_retry_strategy.async');

        self::assertInstanceOf(ChildDefinition::class, $strategy);
        self::assertSame(MessengerDefinitions::ABSTRACT_RETRY_STRATEGY, $strategy->getParent());
        self::assertSame([3, 1000, 2, 0, 0.1], array_values($strategy->getArguments()));
    }

    #[Test]
    public function theRetryStrategyIsConfigurablePerTransport(): void
    {
        $container = BusContainer::builder([], new MessengerOptions(
            transports: [
                'async' => new TransportOptions('in-memory://', retryStrategy: ['max_retries' => 5, 'delay' => 200, 'multiplier' => 3, 'max_delay' => 9000, 'jitter' => 0.0], failureTransport: 'failed'),
                'failed' => new TransportOptions('in-memory://', retryStrategy: 'app.retry'),
            ],
            failureTransport: 'failed',
        ));

        self::assertSame([5, 200, 3, 9000, 0.0], array_values($container->getDefinition('messenger.retry.multiplier_retry_strategy.async')->getArguments()));
        self::assertFalse($container->hasDefinition('messenger.retry.multiplier_retry_strategy.failed'), 'a service id replaces the generated strategy');

        $locator = $container->getDefinition(MessengerDefinitions::RETRY_STRATEGY_LOCATOR)->getArgument(0);
        self::assertSame('messenger.retry.multiplier_retry_strategy.async', (string) $locator['async']);
        self::assertSame('app.retry', (string) $locator['failed']);
    }

    #[Test]
    public function theSendersLocatorGetsTheRoutesAndTheTransportsByAliasAndById(): void
    {
        $container = BusContainer::builder([], new MessengerOptions(
            transports: ['async' => new TransportOptions('in-memory://'), 'failed' => new TransportOptions('in-memory://')],
            failureTransport: 'failed',
            routing: [RecordCommand::class => ['async']],
        ));

        $senders = $container->getDefinition(MessengerDefinitions::SENDERS_LOCATOR);

        self::assertSame([RecordCommand::class => ['async']], $senders->getArgument(0));
        self::assertInstanceOf(Reference::class, $senders->getArgument(1));
        self::assertSame(
            $senders->getArgument(1),
            $container->getDefinition(MessengerDefinitions::RETRY_LISTENER)->getArgument(0),
            'the retry listener resolves the transport by the same locator',
        );
    }

    #[Test]
    public function theFailureTransportIsAliasedAndFillsTheFailureListener(): void
    {
        $container = BusContainer::builder([], $this->options());

        self::assertSame('messenger.transport.failed', (string) $container->getAlias('messenger.failure_transports.default'));

        $listener = $container->getDefinition(MessengerDefinitions::FAILURE_LISTENER);
        self::assertSame(['async' => 'failed', 'failed' => 'failed'], $listener->getArgument(2));
    }

    #[Test]
    public function withoutAFailureTransportTheFailureListenerIsRemoved(): void
    {
        $container = BusContainer::builder();

        self::assertFalse($container->hasDefinition(MessengerDefinitions::FAILURE_LISTENER));
    }

    #[Test]
    public function aFailureTransportThatIsNotATransportIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('the failure transport "nope" is not a valid transport');

        $this->configure(new MessengerOptions(transports: ['async' => new TransportOptions('in-memory://')], failureTransport: 'nope'));
    }

    #[Test]
    public function aRouteToAnUnknownTransportIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('routed to a sender called "nope"');

        $this->configure(new MessengerOptions(routing: [RecordCommand::class => ['nope']]));
    }

    #[Test]
    public function aRouteForAClassThatDoesNotExistIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('class or interface "No\Such\Message" not found');

        $this->configure(new MessengerOptions(routing: ['No\Such\Message' => []]));
    }

    #[Test]
    public function moreThanOneBusNeedsADefaultBus(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('MessengerOptions::$defaultBus');

        $this->configure(new MessengerOptions(buses: ['messenger.bus.a' => new BusOptions(), 'messenger.bus.b' => new BusOptions()]));
    }

    #[Test]
    public function theDefaultBusMustBeAConfiguredBus(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('the default bus "messenger.bus.x" is not a configured bus');

        $this->configure(new MessengerOptions(buses: ['messenger.bus.a' => new BusOptions()], defaultBus: 'messenger.bus.x'));
    }

    #[Test]
    public function aBusThatIsNotTheDefaultGetsAnAliasForItsArgumentName(): void
    {
        $container = $this->configure(new MessengerOptions(
            buses: ['messenger.bus.default' => new BusOptions(), 'messenger.bus.audit' => new BusOptions()],
            defaultBus: 'messenger.bus.default',
        ));

        self::assertTrue($container->hasAlias(MessageBusInterface::class . ' $messengerBusAudit'));
        self::assertSame('messenger.bus.default', (string) $container->getAlias(MessageBusInterface::class));
    }

    private function configure(MessengerOptions $options): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->register(SymfonyClockInterface::class, NativeClock::class);
        MessengerDefinitions::register($container);
        MessengerConfigurator::configure($container, $options);

        return $container;
    }

    private function options(): MessengerOptions
    {
        return new MessengerOptions(
            transports: [
                'async' => new TransportOptions('in-memory://'),
                'failed' => new TransportOptions('in-memory://'),
            ],
            failureTransport: 'failed',
        );
    }
}
