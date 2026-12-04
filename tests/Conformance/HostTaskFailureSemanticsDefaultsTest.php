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

use Middag\Framework\Bus\Conformance\HostTaskFailureSemanticsConformanceTestCase;
use Middag\Framework\Tests\Fixture\HostQueue\ArrayLogger;
use Middag\Framework\Tests\Fixture\HostQueue\FailableInMemoryTransport;
use Middag\Framework\Tests\Fixture\HostQueue\HostProduct;
use Middag\Framework\Tests\Fixture\HostQueue\HostTask;
use PHPUnit\Framework\Attributes\CoversNothing;
use RuntimeException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Retry\RetryStrategyInterface;

/**
 * The task kit run against the reference host task of the framework
 * (`tests/Fixture/HostQueue`): one Worker per envelope, the product booted
 * through the framework's own definitions, no rethrow except a failed retry or
 * failure send and a failed boot. Moodle and WordPress extend the same kit over
 * their own task classes.
 *
 * @internal
 */
#[CoversNothing]
final class HostTaskFailureSemanticsDefaultsTest extends HostTaskFailureSemanticsConformanceTestCase
{
    private ?HostProduct $product = null;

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
            static function (): HostProduct {
                throw new RuntimeException('the product cannot boot');
            },
            $this->fallbackLogger,
        );

        $this->failingBootTask->run('task-' . ++$this->taskId, $envelope);
    }

    protected function hostQueue(): array
    {
        return $this->product()->queue()->envelopes();
    }

    protected function failureTransport(): FailableInMemoryTransport
    {
        return $this->product()->failureTransport();
    }

    protected function retryStrategy(): RetryStrategyInterface
    {
        return $this->product()->retryStrategy();
    }

    protected function failQueueWrites(): void
    {
        $this->product()->queue()->failSends = true;
        $this->product()->failureTransport()->failSends = true;
    }

    protected function originalWasSettled(): bool
    {
        return $this->task()->lastReceiverSettled();
    }

    protected function criticalLog(): array
    {
        return $this->fallbackLogger->messages('critical');
    }

    private function product(): HostProduct
    {
        return $this->product ??= HostProduct::boot();
    }

    private function task(): HostTask
    {
        return $this->task ??= new HostTask(fn (): HostProduct => $this->product(), $this->fallbackLogger);
    }
}
