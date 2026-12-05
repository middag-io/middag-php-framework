<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\EventListener;

use Middag\Framework\Kernel\EventListener\HttpResetServicesListener;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use stdClass;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The terminate listener resets the services after every other terminate
 * listener.
 *
 * @internal
 */
#[CoversClass(HttpResetServicesListener::class)]
final class HttpResetServicesListenerTest extends TestCase
{
    #[Test]
    public function itListensOnTerminateAtMinus1024(): void
    {
        $attributes = (new ReflectionMethod(HttpResetServicesListener::class, '__invoke'))->getAttributes(AsEventListener::class);

        self::assertCount(1, $attributes);
        $declared = $attributes[0]->newInstance();
        self::assertSame(KernelEvents::TERMINATE, $declared->event);
        self::assertSame(-1024, $declared->priority);
    }

    #[Test]
    public function itRunsAfterTheOtherTerminateListeners(): void
    {
        $order = [];
        $resetter = new class($order) implements ResetInterface {
            /** @param list<string> $order */
            public function __construct(private array &$order) {}

            public function reset(): void
            {
                $this->order[] = 'reset';
            }
        };

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(KernelEvents::TERMINATE, new HttpResetServicesListener($resetter), -1024);
        $dispatcher->addListener(KernelEvents::TERMINATE, static function () use (&$order): void {
            $order[] = 'late-listener';
        }, -1000);
        $dispatcher->addListener(KernelEvents::TERMINATE, static function () use (&$order): void {
            $order[] = 'default-listener';
        });

        $dispatcher->dispatch(new stdClass(), KernelEvents::TERMINATE);

        self::assertSame(['default-listener', 'late-listener', 'reset'], $order);
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function withoutAResetterItDoesNothing(): void
    {
        (new HttpResetServicesListener())();
    }
}
