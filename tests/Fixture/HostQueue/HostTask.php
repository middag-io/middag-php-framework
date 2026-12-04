<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixture\HostQueue;

use Closure;
use Middag\Framework\Bus\Worker\WorkerRunOptions;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Throwable;

/**
 * The host task base (FW-008, Host contract, part 3), as a Moodle adhoc task
 * or an Action Scheduler action has it: boot the product, run a Worker over a
 * receiver that yields the task's envelope once, and never rethrow, except
 * what the Worker itself lets through when the retry or failure send fails
 * (the original is then not settled and the host redelivers the task) and a
 * product that cannot boot.
 *
 * A failed boot is remembered for the life of the object, so later tasks of
 * the product rethrow it without booting again and the `critical` line goes to
 * the fallback logger once.
 *
 * @internal
 */
final class HostTask
{
    private ?HostProduct $product = null;

    private ?Throwable $bootFailure = null;

    private ?SingleEnvelopeReceiver $lastReceiver = null;

    /**
     * @param Closure():HostProduct $boot
     */
    public function __construct(
        private readonly Closure $boot,
        private readonly LoggerInterface $fallbackLogger,
    ) {}

    public function run(string $taskId, Envelope $envelope): void
    {
        $product = $this->product($taskId);
        $receiver = new SingleEnvelopeReceiver($envelope);
        $this->lastReceiver = $receiver;

        try {
            $product->workerFactory()->run(
                [HostProduct::TRANSPORT => $receiver],
                new WorkerRunOptions(timeLimit: 30, stopWhenIdle: true, sleepMicroseconds: 0),
            );
        } catch (Throwable $throwable) {
            // The retry or failure send failed: the original stays unacknowledged.
            $product->logger()->critical(sprintf(
                'Task %s: %s failed and could not be sent for retry or to the failure transport (transport message id %s): %s',
                $taskId,
                $envelope->getMessage()::class,
                (string) ($envelope->last(TransportMessageIdStamp::class)?->getId() ?? 'none'),
                $throwable::class,
            ));

            throw $throwable;
        }
    }

    public function lastReceiverSettled(): bool
    {
        return $this->lastReceiver?->settled() ?? false;
    }

    private function product(string $taskId): HostProduct
    {
        if ($this->bootFailure instanceof Throwable) {
            throw $this->bootFailure;
        }

        if ($this->product instanceof HostProduct) {
            return $this->product;
        }

        try {
            return $this->product = ($this->boot)();
        } catch (Throwable $throwable) {
            $this->bootFailure = $throwable;
            $this->fallbackLogger->critical(sprintf('Task %s: the product cannot boot: %s', $taskId, $throwable::class));

            throw $throwable;
        }
    }
}
