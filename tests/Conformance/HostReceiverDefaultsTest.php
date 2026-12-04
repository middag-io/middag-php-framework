<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance;

use Middag\Framework\Bus\Conformance\HostReceiverConformanceTestCase;
use Middag\Framework\Tests\Fixture\HostQueue\ArrayHostQueue;
use Middag\Framework\Tests\Fixture\HostQueue\ArrayLogger;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;

/**
 * The receiver kit run against the reference host queue of the framework
 * (`tests/Fixture/HostQueue`): a tick receiver that yields due rows, removes a
 * row on `ack()` and `reject()`, and rejects and logs an undecodable one.
 * Moodle and WordPress extend the same kit over their own queues.
 *
 * @internal
 */
#[CoversNothing]
final class HostReceiverDefaultsTest extends HostReceiverConformanceTestCase
{
    private ?ArrayHostQueue $queue = null;

    private ?ArrayLogger $logger = null;

    protected function createReceiver(): ReceiverInterface
    {
        $this->logger = new ArrayLogger();

        return $this->queue = new ArrayHostQueue($this->transportName(), $this->logger);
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
