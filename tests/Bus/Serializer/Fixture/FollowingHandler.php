<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Serializer\Fixture;

use RuntimeException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Fails while `$failuresLeft` is above zero, then dispatches a follow-up.
 */
#[AsMessageHandler]
final class FollowingHandler
{
    public static int $failuresLeft = 0;

    public function __construct(private readonly MessageBusInterface $bus) {}

    public function __invoke(FollowingCommand $command): void
    {
        if (self::$failuresLeft > 0) {
            --self::$failuresLeft;

            throw new RuntimeException('following handler down');
        }

        $this->bus->dispatch(new FollowUpCommand($command->value));
    }
}
