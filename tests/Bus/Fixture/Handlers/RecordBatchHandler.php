<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Fixture\Handlers;

use Middag\Framework\Tests\Bus\Fixture\RecordCommand;
use Symfony\Component\Messenger\Handler\Acknowledger;
use Symfony\Component\Messenger\Handler\BatchHandlerInterface;
use Symfony\Component\Messenger\Handler\BatchHandlerTrait;

/**
 * A batch handler is tagged by its interface alone, with no attribute.
 *
 * @internal
 */
final class RecordBatchHandler implements BatchHandlerInterface
{
    use BatchHandlerTrait;

    public function __invoke(RecordCommand $command, ?Acknowledger $ack = null): mixed
    {
        return $this->handle($command, $ack);
    }

    /**
     * @param list<array{0: object, 1: Acknowledger}> $jobs
     */
    private function process(array $jobs): void
    {
        foreach ($jobs as [, $ack]) {
            $ack->ack();
        }
    }
}
