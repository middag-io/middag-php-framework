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

use Middag\Framework\Bus\DependencyInjection\MessengerAutoconfiguration;
use Middag\Framework\Bus\DependencyInjection\MessengerDefinitions;
use Middag\Framework\Tests\Bus\Fixture\AsyncRoutedCommand;
use Middag\Framework\Tests\Bus\Fixture\Handlers\FromTransportHandler;
use Middag\Framework\Tests\Bus\Fixture\Handlers\InvokeHandler;
use Middag\Framework\Tests\Bus\Fixture\Handlers\MethodLevelHandler;
use Middag\Framework\Tests\Bus\Fixture\Handlers\RecordBatchHandler;
use Middag\Framework\Tests\Bus\Fixture\MultiRoutedCommand;
use Middag\Framework\Tests\Bus\Fixture\NullTransportFactory;
use Middag\Framework\Tests\Bus\Fixture\OtherMessage;
use Middag\Framework\Tests\Bus\Fixture\RecordCommand;
use Middag\Framework\Tests\Bus\Fixture\ScheduledTaskFixture;
use Middag\Framework\Tests\Bus\Fixture\ScheduleProviderFixture;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Messenger\Attribute\AsMessage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * One call to `MessengerDefinitions::register()` gives a container the service
 * definitions and the autoconfiguration markers, so `#[AsMessageHandler]` always
 * produces its tag (FW-008, Handlers).
 *
 * @internal
 */
#[CoversClass(MessengerAutoconfiguration::class)]
#[CoversClass(MessengerDefinitions::class)]
final class MessengerAutoconfigurationTest extends TestCase
{
    /** @var array<string, array<string, list<array<string, mixed>>>> */
    private array $tags = [];

    #[Test]
    public function aClassLevelHandlerAttributeTagsTheHandlerWithItsOptions(): void
    {
        $this->capture([InvokeHandler::class, FromTransportHandler::class]);

        $tag = $this->tags[InvokeHandler::class]['messenger.message_handler'];

        self::assertCount(1, $tag);
        self::assertNull($tag[0]['handles']);
        self::assertNull($tag[0]['method']);
        self::assertNull($tag[0]['bus']);

        // FrameworkBundle copies the attribute properties as they are: 7.4 declares
        // `int $priority = 0`, 8.2 declares `?int $priority = null` (no declared priority,
        // the before/after constraints decide). MessengerPass reads `$tag['priority'] ?? 0`
        // on both lines, so either value orders the handler at 0.
        $nullablePriority = false;

        foreach ((new ReflectionClass(AsMessageHandler::class))->getConstructor()?->getParameters() ?? [] as $parameter) {
            if ($parameter->getName() === 'priority') {
                $nullablePriority = $parameter->allowsNull();
            }
        }

        self::assertArrayHasKey('priority', $tag[0]);
        self::assertSame($nullablePriority ? null : 0, $tag[0]['priority']);
        self::assertSame(0, $tag[0]['priority'] ?? 0, 'MessengerPass treats the tag priority as 0');
        self::assertArrayHasKey('from_transport', $tag[0]);
        self::assertSame('low', $this->tags[FromTransportHandler::class]['messenger.message_handler'][0]['from_transport'], 'fromTransport becomes from_transport');
        self::assertArrayNotHasKey('fromTransport', $this->tags[FromTransportHandler::class]['messenger.message_handler'][0]);
    }

    #[Test]
    public function aMethodLevelHandlerAttributeTagsTheMethod(): void
    {
        $this->capture([MethodLevelHandler::class]);

        $methods = array_column($this->tags[MethodLevelHandler::class]['messenger.message_handler'], 'method');

        self::assertSame(['onRecord', 'onOther'], $methods);
    }

    #[Test]
    public function aBatchHandlerIsTaggedByItsInterface(): void
    {
        $this->capture([RecordBatchHandler::class]);

        self::assertArrayHasKey('messenger.message_handler', $this->tags[RecordBatchHandler::class]);
    }

    #[Test]
    public function aTransportFactoryIsTaggedByItsInterface(): void
    {
        $this->capture([NullTransportFactory::class]);

        self::assertArrayHasKey('messenger.transport_factory', $this->tags[NullTransportFactory::class]);
    }

    #[Test]
    public function aMessageIsExcludedFromTheServicesAndCarriesItsTransports(): void
    {
        $this->capture([AsyncRoutedCommand::class, MultiRoutedCommand::class]);

        $single = $this->tags[AsyncRoutedCommand::class];
        self::assertArrayHasKey('container.excluded', $single, 'a message is not a service');
        self::assertSame([['transports' => ['async']] + $this->serializedTypeName()], $single['messenger.message']);

        $transports = array_column($this->tags[MultiRoutedCommand::class]['messenger.message'], 'transports');
        self::assertSame([['async'], ['low']], $transports, 'the repeated attribute gives one tag each');
    }

    #[Test]
    public function aMessageTagExistsWhateverTheInstalledAsMessageHas(): void
    {
        // 7.4 FrameworkBundle only tags container.excluded; the framework tags
        // messenger.message itself on both lines, and writes serializedTypeName
        // only where the installed AsMessage has it.
        $this->capture([AsyncRoutedCommand::class]);

        $tag = $this->tags[AsyncRoutedCommand::class]['messenger.message'][0];

        self::assertSame(property_exists(AsMessage::class, 'serializedTypeName'), array_key_exists('serializedTypeName', $tag));
    }

    #[Test]
    public function aCommandIsExcludedFromTheServices(): void
    {
        $this->capture([RecordCommand::class]);

        self::assertArrayHasKey('container.excluded', $this->tags[RecordCommand::class]);
        self::assertArrayNotHasKey('messenger.message', $this->tags[RecordCommand::class]);
    }

    #[Test]
    public function aPlainMessageWithNoMarkerIsLeftAlone(): void
    {
        $this->capture([OtherMessage::class]);

        self::assertSame([], $this->tags[OtherMessage::class], 'a sync-only message is kept out with #[Exclude] or the discovery glob (FW-022)');
    }

    #[Test]
    public function aScheduleProviderAndItsTasksAreTagged(): void
    {
        $this->capture([ScheduleProviderFixture::class, ScheduledTaskFixture::class]);

        self::assertSame([['name' => 'nightly']], $this->tags[ScheduleProviderFixture::class]['scheduler.schedule_provider']);

        $tasks = $this->tags[ScheduledTaskFixture::class]['scheduler.task'];
        self::assertCount(2, $tasks);

        $byTrigger = array_column($tasks, null, 'trigger');
        self::assertSame('0 3 * * *', $byTrigger['cron']['expression']);
        self::assertSame('1 hour', $byTrigger['every']['frequency']);
        self::assertSame('tick', $byTrigger['every']['method'], 'a method-level task tags its method');
    }

    #[Test]
    public function theDefinitionsOfTheFixedPartAreRegistered(): void
    {
        $container = new ContainerBuilder();
        MessengerDefinitions::register($container);

        foreach (['messenger.senders_locator', 'messenger.receiver_locator', 'messenger.retry_strategy_locator', 'messenger.transport_factory', 'messenger.routable_message_bus', 'messenger.redispatch_message_handler', 'messenger.default_serializer'] as $id) {
            self::assertTrue($container->has($id), $id);
        }
    }

    /**
     * Registers the classes as discovery does, on a container that got nothing
     * but `MessengerDefinitions::register()`, and reads their tags right after
     * Symfony's autoconfiguration (priority 100) has run.
     *
     * @param list<class-string> $classes
     */
    private function capture(array $classes): void
    {
        $container = new ContainerBuilder();
        MessengerDefinitions::register($container);

        foreach ($classes as $class) {
            $container->register($class, $class)->setAutoconfigured(true);
        }

        $tags = &$this->tags;
        $container->addCompilerPass(new class($classes, $tags) implements CompilerPassInterface {
            /**
             * @param list<class-string>                                       $classes
             * @param array<string, array<string, list<array<string, mixed>>>> $tags
             */
            public function __construct(private readonly array $classes, private array &$tags) {}

            public function process(ContainerBuilder $container): void
            {
                foreach ($this->classes as $class) {
                    $this->tags[$class] = $container->getDefinition($class)->getTags();
                }

                throw new RuntimeException('captured');
            }
        }, PassConfig::TYPE_BEFORE_OPTIMIZATION, 90);

        try {
            $container->compile();
            self::fail('The capture pass stops the compile.');
        } catch (RuntimeException $runtimeException) {
            self::assertSame('captured', $runtimeException->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function serializedTypeName(): array
    {
        return property_exists(AsMessage::class, 'serializedTypeName') ? ['serializedTypeName' => null] : [];
    }
}
