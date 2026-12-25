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

use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\DependencyInjection\MessengerConfigurator;
use Middag\Framework\Bus\DependencyInjection\MessengerDefinitions;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\ProfilingMiddlewarePass;
use Middag\Framework\Bus\MessageBusFactory;
use Middag\Framework\Bus\Middleware\RejectLostDeliveryMiddleware;
use Middag\Framework\Observability\Contract\ProfileCollectorInterface;
use Middag\Framework\Observability\ProfileCollector;
use Middag\Framework\Tests\Bus\Fixture\Handlers\InvokeHandler;
use Middag\Framework\Tests\Bus\Support\BusContainer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\DecodeFailedMessageMiddleware;
use Symfony\Component\Messenger\Middleware\FailedMessageProcessingMiddleware;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\RejectRedeliveredMessageMiddleware;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;

/**
 * The service ids and the default middleware stack equal what FrameworkBundle's
 * `messenger.php` and `registerMessengerConfiguration()` build for the line
 * installed (FW-008, Definitions that mirror FrameworkBundle).
 *
 * `symfony/framework-bundle` is not a dependency, so the reference is the table
 * below, copied from `Resources/config/messenger.php` of the 7.4 and 8.1 tags,
 * and the default middleware of `FrameworkExtension::registerMessengerConfiguration()`
 * of the same tags.
 *
 * @internal
 */
#[CoversClass(MessengerDefinitions::class)]
#[CoversClass(MessengerConfigurator::class)]
#[CoversClass(MessageBusFactory::class)]
final class MessengerDefinitionsParityTest extends TestCase
{
    /**
     * Every id `messenger.php` defines on 7.4, and the id of every alias (marked).
     * 8.1 adds {@see self::FRAMEWORK_BUNDLE_81_ADDITIONS}.
     */
    private const array FRAMEWORK_BUNDLE_74 = [
        'messenger.senders_locator',
        'messenger.middleware.send_message',
        'messenger.transport.symfony_serializer',
        'serializer.normalizer.flatten_exception',
        '.messenger.transport.native_php_serializer',
        'messenger.transport.native_php_serializer',
        'messenger.default_serializer',
        'messenger.signing_serializer',
        '.messenger.signing_serializer.signing_key',
        'messenger.middleware.handle_message',
        'messenger.middleware.deduplicate_middleware',
        'messenger.middleware.add_default_stamps_middleware',
        'messenger.middleware.add_bus_name_stamp_middleware',
        'messenger.middleware.dispatch_after_current_bus',
        'messenger.middleware.validation',
        'messenger.middleware.reject_redelivered_message_middleware',
        'messenger.middleware.failed_message_processing_middleware',
        'messenger.middleware.traceable',
        'messenger.middleware.router_context',
        'messenger.receiver_locator',
        'messenger.transport_factory',
        'messenger.transport.amqp.factory',
        'messenger.transport.redis.factory',
        'messenger.transport.sync.factory',
        'messenger.transport.in_memory.factory',
        'messenger.transport.sqs.factory',
        'messenger.transport.beanstalkd.factory',
        'messenger.retry_strategy_locator',
        'messenger.retry.abstract_multiplier_retry_strategy',
        'messenger.rate_limiter_locator',
        'messenger.retry.send_failed_message_for_retry_listener',
        'messenger.failure.add_error_details_stamp_listener',
        'messenger.failure.send_failed_message_to_failure_transport_listener',
        'messenger.listener.dispatch_pcntl_signal_listener',
        'messenger.listener.stop_worker_on_restart_signal_listener',
        'messenger.listener.stop_worker_on_stop_exception_listener',
        'messenger.listener.reset_services',
        'messenger.listener.reset_memory_usage',
        'messenger.routable_message_bus',
        'messenger.redispatch_message_handler',
    ];

    private const array FRAMEWORK_BUNDLE_81_ADDITIONS = [
        'messenger.failure.release_deduplication_lock_on_failure_listener',
        'messenger.transport.serializer_locator',
        'messenger.middleware.decode_failed_message_middleware',
    ];

    /**
     * What FW-008 leaves out ("Not defined"): the AMQP, Redis, SQS and Beanstalkd
     * factories, `PhpSerializer`, the signing serializer, the lock-based
     * deduplication middleware and its listeners, and the `traceable` middleware;
     * plus the listeners and middleware of services the framework has no use for
     * (the Symfony serializer, the router, the rate limiter, console signals).
     */
    private const array NOT_DEFINED = [
        'messenger.transport.symfony_serializer',
        'serializer.normalizer.flatten_exception',
        '.messenger.transport.native_php_serializer',
        'messenger.transport.native_php_serializer',
        'messenger.signing_serializer',
        '.messenger.signing_serializer.signing_key',
        'messenger.middleware.deduplicate_middleware',
        'messenger.middleware.traceable',
        'messenger.middleware.router_context',
        'messenger.transport.amqp.factory',
        'messenger.transport.redis.factory',
        'messenger.transport.sqs.factory',
        'messenger.transport.beanstalkd.factory',
        'messenger.rate_limiter_locator',
        'messenger.listener.dispatch_pcntl_signal_listener',
        'messenger.listener.stop_worker_on_restart_signal_listener',
        'messenger.failure.release_deduplication_lock_on_failure_listener',
    ];

    /**
     * What the framework adds to FrameworkBundle's ids: the profiling and
     * user-context middleware, and the `doctrine://` factory over the container's DBAL
     * connection when the packages are installed.
     */
    private const array OWN = [
        'messenger.middleware.middag_profiling',
        'messenger.middleware.middag_user_context',
        'messenger.middleware.middag_user_context_frame',
        'messenger.transport.doctrine.factory',
    ];

    /** The abstract definitions of `messenger.php` that the framework defines. */
    private const array ABSTRACT = [
        'messenger.middleware.send_message',
        'messenger.middleware.handle_message',
        'messenger.middleware.add_bus_name_stamp_middleware',
        'messenger.retry.abstract_multiplier_retry_strategy',
    ];

    #[Test]
    public function everyDefinedIdIsAFrameworkBundleIdOrDocumentedAsOwn(): void
    {
        $defined = $this->definedIds();

        $unknown = array_values(array_diff($defined, $this->frameworkBundleIds(), self::OWN));

        self::assertSame([], $unknown, 'an id that FrameworkBundle does not define and the ADR does not list as own');
    }

    #[Test]
    public function everyFrameworkBundleIdIsDefinedOrDocumentedAsNotDefined(): void
    {
        $missing = array_values(array_diff($this->frameworkBundleIds(), $this->definedIds(), self::NOT_DEFINED));

        self::assertSame([], $missing, 'a FrameworkBundle id that the framework neither defines nor lists as not defined');
    }

    #[Test]
    public function theLineSpecificIdsFollowTheInstalledLine(): void
    {
        $defined = $this->definedIds();
        $eightOne = MessengerDefinitions::hasDecodeFailedMiddleware();

        self::assertSame($eightOne, in_array('messenger.middleware.decode_failed_message_middleware', $defined, true));
        self::assertSame($eightOne, in_array('messenger.transport.serializer_locator', $defined, true));
        self::assertSame($eightOne, class_exists(DecodeFailedMessageMiddleware::class));
    }

    #[Test]
    public function theMiddlewareThatTakeArgumentsAreAbstract(): void
    {
        $container = $this->definitions();

        foreach (self::ABSTRACT as $id) {
            self::assertTrue($container->getDefinition($id)->isAbstract(), $id);
        }

        foreach (['add_default_stamps_middleware', 'dispatch_after_current_bus', 'reject_redelivered_message_middleware', 'failed_message_processing_middleware'] as $id) {
            self::assertFalse($container->getDefinition('messenger.middleware.' . $id)->isAbstract(), $id);
        }
    }

    #[Test]
    public function theDefaultStackIsFrameworkBundlesInSymfonysOrder(): void
    {
        $container = new ContainerBuilder();
        $this->definitions($container);
        MessengerConfigurator::configure($container, new MessengerOptions());

        $ids = array_column($container->getParameter('messenger.bus.default.middleware'), 'id');

        $expected = [
            'add_default_stamps_middleware',
            'add_bus_name_stamp_middleware',
            'reject_redelivered_message_middleware',
            'dispatch_after_current_bus',
            ...(MessengerDefinitions::hasDecodeFailedMiddleware() ? ['decode_failed_message_middleware'] : []),
            'failed_message_processing_middleware',
            'send_message',
            'handle_message',
        ];

        self::assertSame($expected, $ids);
    }

    #[Test]
    public function theProfilingMiddlewareIsFirstWhenACollectorIsBound(): void
    {
        $container = new ContainerBuilder();
        $container->register(ProfileCollectorInterface::class, ProfileCollector::class);
        $this->definitions($container);
        MessengerConfigurator::configure($container, new MessengerOptions());
        (new ProfilingMiddlewarePass())->process($container);

        $ids = array_column($container->getParameter('messenger.bus.default.middleware'), 'id');

        self::assertSame('middag_profiling', $ids[0]);
        self::assertSame('add_default_stamps_middleware', $ids[1]);
    }

    #[Test]
    public function theMiddlewareArgumentsAreTheBusIdAndTheAllowFlags(): void
    {
        $container = new ContainerBuilder();
        $this->definitions($container);
        MessengerConfigurator::configure($container, new MessengerOptions());

        $byId = array_column($container->getParameter('messenger.bus.default.middleware'), null, 'id');

        self::assertSame(['messenger.bus.default'], $byId['add_bus_name_stamp_middleware']['arguments']);
        self::assertSame([true], $byId['send_message']['arguments'], 'allowNoSenders is true');
        self::assertSame(
            MessengerDefinitions::hasDecodeFailedMiddleware() ? ['index_1' => false] : [false],
            $byId['handle_message']['arguments'],
            'allowNoHandlers is false; 8.1 passes it by key because the clock is the third argument',
        );
    }

    #[Test]
    public function theCompiledStackHasTheMiddlewareOfTheListInOrder(): void
    {
        $bus = BusContainer::build([InvokeHandler::class])->get('messenger.bus.default');

        $short = array_map(static fn (string $class): string => substr(strrchr($class, '\\') ?: $class, 1), BusContainer::stack($bus));

        self::assertSame(
            [
                'AddDefaultStampsMiddleware',
                'AddBusNameStampMiddleware',
                // Symfony's, for doctrine:// too (FW-008, Deliberate exceptions).
                'RejectLostDeliveryMiddleware',
                'DispatchAfterCurrentBusMiddleware',
                ...(MessengerDefinitions::hasDecodeFailedMiddleware() ? ['DecodeFailedMessageMiddleware'] : []),
                'FailedMessageProcessingMiddleware',
                'SendMessageMiddleware',
                'HandleMessageMiddleware',
            ],
            $short,
        );
    }

    #[Test]
    public function theMessageBusFactoryBuildsTheSameStackAsTheContainer(): void
    {
        $container = BusContainer::build([InvokeHandler::class]);

        $fromContainer = array_values(array_filter(
            BusContainer::stack($container->get('messenger.bus.default')),
            static fn (string $class): bool => $class !== DecodeFailedMessageMiddleware::class,
        ));

        $fromFactory = BusContainer::stack((new MessageBusFactory())->create(
            new HandlersLocator([]),
            new SendersLocator([], $container),
        ));

        // The factory has no failure transport, so it keeps Symfony's own class.
        self::assertSame(
            array_map(static fn (string $class): string => $class === RejectLostDeliveryMiddleware::class ? RejectRedeliveredMessageMiddleware::class : $class, $fromContainer),
            $fromFactory,
        );
    }

    #[Test]
    public function theFactoryOmitsTheSendMiddlewareWithoutSenders(): void
    {
        $stack = BusContainer::stack((new MessageBusFactory())->create(new HandlersLocator([])));

        self::assertNotContains(SendMessageMiddleware::class, $stack);
    }

    #[Test]
    public function theFactoryHandsTheDispatcherToTheSendMiddleware(): void
    {
        $dispatcher = new EventDispatcher();
        $bus = (new MessageBusFactory())->create(new HandlersLocator([]), new SendersLocator([], new ServiceLocator([])), $dispatcher);

        $send = $this->middleware($bus, SendMessageMiddleware::class);

        self::assertSame($dispatcher, (new ReflectionProperty(SendMessageMiddleware::class, 'eventDispatcher'))->getValue($send));
    }

    #[Test]
    public function middlewareGivenToTheFactoryJoinsBetweenFailedProcessingAndSend(): void
    {
        $marker = new class implements MiddlewareInterface {
            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                return $stack->next()->handle($envelope, $stack);
            }
        };

        $stack = BusContainer::stack((new MessageBusFactory())->create(
            new HandlersLocator([]),
            new SendersLocator([], new ServiceLocator([])),
            null,
            [$marker],
        ));

        $position = array_search($marker::class, $stack, true);

        self::assertIsInt($position);
        self::assertSame(FailedMessageProcessingMiddleware::class, $stack[$position - 1]);
        self::assertSame(SendMessageMiddleware::class, $stack[$position + 1]);
    }

    #[Test]
    public function theDefaultSerializerIsTheCommandSerializer(): void
    {
        $container = $this->definitions();

        self::assertSame(CommandSerializer::class, (string) $container->getAlias('messenger.default_serializer'));
        self::assertSame(CommandSerializer::class, $container->getDefinition(CommandSerializer::class)->getClass());
    }

    /**
     * @return list<string>
     */
    private function definedIds(): array
    {
        $container = $this->definitions();

        return array_values(array_filter(
            array_merge(array_keys($container->getDefinitions()), array_keys($container->getAliases())),
            static fn (string $id): bool => str_starts_with($id, 'messenger.') || str_starts_with($id, '.messenger.') || str_starts_with($id, 'serializer.'),
        ));
    }

    /**
     * @return list<string>
     */
    private function frameworkBundleIds(): array
    {
        $ids = self::FRAMEWORK_BUNDLE_74;

        if (MessengerDefinitions::hasDecodeFailedMiddleware()) {
            $ids = [...$ids, ...self::FRAMEWORK_BUNDLE_81_ADDITIONS];
        }

        return $ids;
    }

    private function definitions(?ContainerBuilder $container = null): ContainerBuilder
    {
        $container ??= new ContainerBuilder();
        MessengerDefinitions::register($container);

        return $container;
    }

    private function middleware(MessageBus $bus, string $class): MiddlewareInterface
    {
        $aggregate = (new ReflectionProperty(MessageBus::class, 'middlewareAggregate'))->getValue($bus);

        foreach ($aggregate->getIterator() as $middleware) {
            if ($middleware instanceof $class) {
                return $middleware;
            }
        }

        self::fail('No ' . $class . ' in the stack.');
    }
}
