<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Container;

use ArrayObject;
use Middag\Framework\Kernel\Container\EventDispatcherRegistrar;
use Middag\Framework\Kernel\Container\KernelPasses;
use Middag\Framework\Kernel\Container\LimitedEventDispatcher;
use Middag\Framework\Tests\Bus\Command\Fixture\RecordingLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface as PsrEventDispatcherInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use stdClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Two events that call each other stop at 16, with one warning, and nothing of
 * what already ran is lost.
 *
 * @internal
 */
#[CoversClass(LimitedEventDispatcher::class)]
#[CoversClass(EventDispatcherRegistrar::class)]
final class LimitedEventDispatcherTest extends TestCase
{
    #[Test]
    public function twoEventsThatCallEachOtherStopAtSixteenAndTheOnesAroundFinish(): void
    {
        $logger = new RecordingLogger();
        $dispatcher = new LimitedEventDispatcher(new EventDispatcher(), static fn (): LoggerInterface => $logger);
        $started = [];
        $finished = [];
        $refused = null;

        foreach (['enrolled' => 'certified', 'certified' => 'enrolled'] as $event => $next) {
            $dispatcher->addListener($event, static function () use ($dispatcher, $event, $next, &$started, &$finished, &$refused): void {
                $started[] = $event;
                $sent = new stdClass();
                $received = $dispatcher->dispatch($sent, $next);
                $refused ??= $received === $sent;
                $finished[] = $event;
            });
        }

        $event = new stdClass();
        self::assertSame($event, $dispatcher->dispatch($event, 'enrolled'));

        self::assertCount(LimitedEventDispatcher::MAX_DEPTH, $started);
        self::assertCount(LimitedEventDispatcher::MAX_DEPTH, $finished, 'every listener that started also finished');
        self::assertTrue($refused, 'whoever dispatched the refused event receives it back');
        self::assertCount(1, $logger->records);
        self::assertSame('warning', $logger->records[0]['level']);
        self::assertSame('enrolled', $logger->records[0]['context']['event']);
        self::assertStringContainsString('enrolled > certified > enrolled', $logger->records[0]['context']['chain']);
    }

    #[Test]
    public function aChainWarnsOnceAndTheNextOneStartsFromZeroAlsoAfterAnError(): void
    {
        $logger = new RecordingLogger();
        $dispatcher = new LimitedEventDispatcher(new EventDispatcher(), static fn (): LoggerInterface => $logger);
        $runs = 0;
        $dispatcher->addListener('circle', static function () use ($dispatcher, &$runs): void {
            if (++$runs > 100) {
                throw new RuntimeException('The limit did not hold.');
            }

            $dispatcher->dispatch(new stdClass(), 'circle');
            $dispatcher->dispatch(new stdClass(), 'other');
        });
        $dispatcher->addListener('broken', static fn (): never => throw new RuntimeException('A listener broke.'));

        $dispatcher->dispatch(new stdClass(), 'circle');
        self::assertCount(1, $logger->records, 'one warning for the whole chain');

        for ($i = 0; $i < 20; ++$i) {
            try {
                $dispatcher->dispatch(new stdClass(), 'broken');
                self::fail('The error of a listener reaches whoever dispatched.');
            } catch (RuntimeException $runtimeException) {
                self::assertSame('A listener broke.', $runtimeException->getMessage());
            }
        }

        $runs = 0;
        $dispatcher->dispatch(new stdClass(), 'circle');
        self::assertSame(LimitedEventDispatcher::MAX_DEPTH, $runs);
        self::assertCount(2, $logger->records);
    }

    #[Test]
    public function manyEventsOneAfterTheOtherAreNotAChain(): void
    {
        $logger = new RecordingLogger();
        $dispatcher = new LimitedEventDispatcher(new EventDispatcher(), static fn (): LoggerInterface => $logger);
        $heard = 0;
        $dispatcher->addListener('inner', static function () use (&$heard): void {
            ++$heard;
        });
        $dispatcher->addListener('outer', static function () use ($dispatcher): void {
            for ($i = 0; $i < 50; ++$i) {
                $dispatcher->dispatch(new stdClass(), 'inner');
            }
        });

        $dispatcher->dispatch(new stdClass(), 'outer');

        self::assertSame(50, $heard);
        self::assertSame([], $logger->records);
    }

    #[Test]
    public function theListenersAreTheOnesOfTheDispatcherInside(): void
    {
        $inner = new EventDispatcher();
        $dispatcher = new LimitedEventDispatcher($inner, static fn (): ?LoggerInterface => null);
        $listener = static function (): void {};
        $subscriber = new class implements EventSubscriberInterface {
            public static function getSubscribedEvents(): array
            {
                return ['saved' => 'onSaved'];
            }

            public function onSaved(): void {}
        };

        $dispatcher->addListener('saved', $listener, 5);
        $dispatcher->addSubscriber($subscriber);

        self::assertSame($inner->getListeners('saved'), $dispatcher->getListeners('saved'));
        self::assertSame(5, $dispatcher->getListenerPriority('saved', $listener));
        self::assertTrue($dispatcher->hasListeners('saved'));

        $dispatcher->removeListener('saved', $listener);
        $dispatcher->removeSubscriber($subscriber);
        self::assertFalse($inner->hasListeners('saved'));
    }

    #[Test]
    public function theContainerGivesItByInterfaceAndByTheRegistrarAndKeepsTheServiceOfSymfony(): void
    {
        $logger = new RecordingLogger();
        $container = new ContainerBuilder();
        $container->register('probe', ArrayObject::class)->setPublic(true)->setArguments([[new Reference(PsrEventDispatcherInterface::class)]]);
        $container->register(LoggerInterface::class)->setSynthetic(true)->setPublic(true);
        KernelPasses::register($container);
        $container->compile();
        $container->set(LoggerInterface::class, $logger);

        $dispatcher = EventDispatcherRegistrar::resolve($container);
        self::assertInstanceOf(LimitedEventDispatcher::class, $dispatcher);

        $probe = $container->get('probe');
        self::assertInstanceOf(ArrayObject::class, $probe);
        self::assertSame($dispatcher, $probe[0]);

        $plain = $container->get(EventDispatcherRegistrar::SERVICE_ID);
        self::assertInstanceOf(EventDispatcher::class, $plain);

        $plain->addListener('circle', static function () use ($dispatcher): void {
            $dispatcher->dispatch(new stdClass(), 'circle');
        });
        $dispatcher->dispatch(new stdClass(), 'circle');
        self::assertCount(1, $logger->records);
    }
}
