<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Fixture\UserContext;

use Middag\Framework\Bus\Context\UserContextStamp;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Handler\Acknowledger;
use Symfony\Component\Messenger\Handler\BatchHandlerInterface;
use Symfony\Component\Messenger\Handler\BatchHandlerTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * A batch handler of two items that sends one follow-up per item when it
 * flushes: with no stamp (the follow-up inherits the flush's frame), or with
 * the stamp of the item's user.
 *
 * @internal
 */
#[AsMessageHandler]
final class BatchItemHandler implements BatchHandlerInterface
{
    use BatchHandlerTrait;

    public function __construct(private readonly MessageBusInterface $bus) {}

    public function __invoke(BatchItem $item, ?Acknowledger $ack = null): mixed
    {
        return $this->handle($item, $ack);
    }

    /**
     * @param list<array{BatchItem, Acknowledger}> $jobs
     */
    private function process(array $jobs): void
    {
        foreach ($jobs as [$item, $ack]) {
            $stamps = [new TransportNamesStamp(['async'])];

            if ($item->stampEachItem) {
                $stamps[] = new UserContextStamp($item->userId);
            }

            $this->bus->dispatch(new SentMessage('follow-up'), $stamps);
            $ack->ack();
        }
    }

    private function getBatchSize(): int
    {
        return 2;
    }
}
