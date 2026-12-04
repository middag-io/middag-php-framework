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

use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Tests\Bus\Fixture\AsyncRoutedCommand;
use Middag\Framework\Tests\Bus\Fixture\HandlerLog;
use Middag\Framework\Tests\Bus\Fixture\Handlers\InvokeHandler;
use Middag\Framework\Tests\Bus\Fixture\OtherMessage;
use Middag\Framework\Tests\Bus\Fixture\RecordCommand;
use Middag\Framework\Tests\Bus\Support\BusContainer;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Messenger\Exception\NoHandlerForMessageException;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Handlers stay private, the locator `MessengerPass` builds for each bus is the
 * only reader, and a message with no handler fails: inline at once, in a worker
 * once the retries are spent. Nothing is dropped silently (FW-008, Handlers).
 *
 * @internal
 */
#[CoversNothing]
final class HandlerResolutionTest extends TestCase
{
    protected function setUp(): void
    {
        HandlerLog::reset();
    }

    #[Test]
    public function aHandlerIsPrivateAndReachedOnlyByTheBusLocator(): void
    {
        $locatorSeen = null;
        $container = BusContainer::build(
            [InvokeHandler::class],
            null,
            static function (ContainerBuilder $container) use (&$locatorSeen): void {
                $container->addCompilerPass(new class($locatorSeen) implements CompilerPassInterface {
                    public function __construct(private mixed &$seen) {}

                    public function process(ContainerBuilder $container): void
                    {
                        $locator = $container->getDefinition('messenger.bus.default.messenger.handlers_locator');
                        $handler = $container->getDefinition(InvokeHandler::class);

                        $descriptors = [];
                        foreach ($container->getDefinitions() as $id => $definition) {
                            foreach ($definition->getArguments() as $argument) {
                                if ($argument instanceof Reference && (string) $argument === InvokeHandler::class) {
                                    $descriptors[] = $id;
                                }
                            }
                        }

                        $this->seen = [
                            'locator_class' => $locator->getClass(),
                            'mapped' => array_keys($locator->getArgument(0)),
                            'iterator' => $locator->getArgument(0)[RecordCommand::class] instanceof IteratorArgument,
                            'public' => $handler->isPublic(),
                            'readers' => $descriptors,
                        ];
                    }
                }, PassConfig::TYPE_BEFORE_OPTIMIZATION, -64);
            },
        );

        self::assertIsArray($locatorSeen);
        self::assertSame(HandlersLocator::class, $locatorSeen['locator_class']);
        self::assertContains(RecordCommand::class, $locatorSeen['mapped']);
        self::assertTrue($locatorSeen['iterator']);
        self::assertFalse($locatorSeen['public'], 'a handler is never public');
        self::assertCount(1, $locatorSeen['readers'], 'one descriptor reads the handler');
        self::assertStringStartsWith('.messenger.handler_descriptor.', $locatorSeen['readers'][0]);
        self::assertFalse($container->has(InvokeHandler::class), 'code outside the container cannot get a handler');
    }

    #[Test]
    public function aMessageWithNoHandlerFailsAtOnceOnASyncDispatch(): void
    {
        $bus = BusContainer::build([InvokeHandler::class])->get('messenger.bus.default');

        $this->expectException(NoHandlerForMessageException::class);

        $bus->dispatch(new OtherMessage('orphan'));
    }

    #[Test]
    public function aQueuedMessageWithNoHandlerFailsInTheWorkerAndReachesTheFailureTransport(): void
    {
        $container = BusContainer::build([], new MessengerOptions(
            transports: [
                'async' => new TransportOptions('in-memory://', retryStrategy: ['max_retries' => 1, 'delay' => 0, 'multiplier' => 1, 'jitter' => 0.0]),
                'failed' => new TransportOptions('in-memory://'),
            ],
            failureTransport: 'failed',
        ));
        $async = $container->get('messenger.transport.async');
        $failed = $container->get('messenger.transport.failed');
        self::assertInstanceOf(InMemoryTransport::class, $async);
        self::assertInstanceOf(InMemoryTransport::class, $failed);

        $container->get('messenger.bus.default')->dispatch(new AsyncRoutedCommand('orphan'));

        BusContainer::drain($container, ['async' => $async]);

        $sent = $failed->getSent();
        self::assertCount(1, $sent, 'the message was not dropped: it is in the failure transport');
        self::assertNotNull($sent[0]->last(SentToFailureTransportStamp::class));
        self::assertSame(NoHandlerForMessageException::class, $sent[0]->last(ErrorDetailsStamp::class)?->getExceptionClass());
        self::assertSame([], $async->get(), 'and it is not waiting on the queue');
    }
}
