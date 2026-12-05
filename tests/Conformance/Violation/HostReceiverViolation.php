<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Violation;

use Middag\Framework\Bus\Conformance\HostReceiverConformanceTestCase;
use Middag\Framework\Tests\Fixture\HostQueue\ArrayHostQueue;
use Middag\Framework\Tests\Fixture\HostQueue\ArrayLogger;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * A host receiver that leaves a settled row in the queue.
 *
 * @internal
 */
#[CoversNothing]
final class HostReceiverViolation extends HostReceiverConformanceTestCase implements ViolatesTheKit
{
    private ?ArrayHostQueue $queue = null;

    private ?ArrayLogger $logger = null;

    public static function brokenClauses(): array
    {
        return ['ackAndRejectEmptyTheQueue'];
    }

    protected function createReceiver(): TransportInterface
    {
        $this->logger = new ArrayLogger();
        $this->queue = new ArrayHostQueue($this->transportName(), $this->logger);

        return new LeakyReceiver($this->queue);
    }

    protected function enqueue(Envelope $envelope, int $delayMs = 0): void
    {
        $this->queue()->enqueue($envelope, $delayMs);
    }

    protected function pendingCount(): int
    {
        return $this->queue()->count();
    }

    protected function insertUndecodableRow(): void
    {
        $this->queue()->insertUndecodableRow();
    }

    protected function loggedMessages(): array
    {
        return $this->logger?->messages() ?? [];
    }

    private function queue(): ArrayHostQueue
    {
        \assert($this->queue instanceof ArrayHostQueue, 'createReceiver() runs first');

        return $this->queue;
    }
}
