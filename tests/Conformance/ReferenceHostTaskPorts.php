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

use Middag\Framework\Tests\Fixture\HostQueue\ArrayLogger;
use Middag\Framework\Tests\Fixture\HostQueue\FailableInMemoryTransport;
use Middag\Framework\Tests\Fixture\HostQueue\HostPlugin;
use Middag\Framework\Tests\Fixture\HostQueue\HostTask;
use RuntimeException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Retry\RetryStrategyInterface;

/**
 * The reference host task of the framework (`tests/Fixture/HostQueue`) as the
 * hooks of the task kit: one Worker per envelope, the plugin booted through
 * the framework's own definitions, no rethrow except a failed retry or failure
 * send and a failed boot.
 */
trait ReferenceHostTaskPorts
{
    private ?HostPlugin $plugin = null;

    private ?HostTask $task = null;

    private int $taskId = 0;

    private ?HostTask $failingBootTask = null;

    private ArrayLogger $fallbackLogger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fallbackLogger = new ArrayLogger();
    }

    protected function runTask(Envelope $envelope): void
    {
        $this->task()->run('task-' . ++$this->taskId, $envelope);
    }

    protected function runTaskWithFailingBoot(Envelope $envelope): void
    {
        $this->failingBootTask ??= new HostTask(
            static function (): HostPlugin {
                throw new RuntimeException('the plugin cannot boot');
            },
            $this->fallbackLogger,
        );

        $this->failingBootTask->run('task-' . ++$this->taskId, $envelope);
    }

    protected function hostQueue(): array
    {
        return $this->plugin()->queue()->envelopes();
    }

    protected function failureTransport(): FailableInMemoryTransport
    {
        return $this->plugin()->failureTransport();
    }

    protected function retryStrategy(): RetryStrategyInterface
    {
        return $this->plugin()->retryStrategy();
    }

    protected function failQueueWrites(): void
    {
        $this->plugin()->queue()->failSends = true;
        $this->plugin()->failureTransport()->failSends = true;
    }

    protected function originalWasSettled(): bool
    {
        return $this->task()->lastReceiverSettled();
    }

    protected function criticalLog(): array
    {
        return $this->fallbackLogger->messages('critical');
    }

    private function plugin(): HostPlugin
    {
        return $this->plugin ??= HostPlugin::boot();
    }

    private function task(): HostTask
    {
        return $this->task ??= new HostTask(fn (): HostPlugin => $this->plugin(), $this->fallbackLogger);
    }
}
