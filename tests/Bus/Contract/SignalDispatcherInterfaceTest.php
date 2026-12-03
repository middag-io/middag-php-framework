<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Contract;

use Middag\Framework\Bus\Contract\SignalDispatcherInterface;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\EventDispatcher\StoppableEventInterface;
use stdClass;

/**
 * The signal dispatcher is a PSR-14 dispatcher: any PSR-14 consumer accepts it.
 *
 * @internal
 */
#[CoversNothing]
final class SignalDispatcherInterfaceTest extends TestCase
{
    #[Test]
    public function itExtendsThePsr14EventDispatcher(): void
    {
        self::assertTrue(is_subclass_of(SignalDispatcherInterface::class, EventDispatcherInterface::class));
    }

    #[Test]
    public function anImplementationServesAPsr14Consumer(): void
    {
        $dispatcher = new class implements SignalDispatcherInterface {
            public function dispatch(object $signal): object
            {
                if ($signal instanceof StoppableEventInterface && $signal->isPropagationStopped()) {
                    return $signal;
                }

                if ($signal instanceof stdClass) {
                    $signal->seen = true;
                }

                return $signal;
            }
        };

        $publish = static fn (EventDispatcherInterface $psr14, object $event): object => $psr14->dispatch($event);

        $event = new stdClass();

        self::assertSame($event, $publish($dispatcher, $event));
        self::assertTrue($event->seen);
    }
}
