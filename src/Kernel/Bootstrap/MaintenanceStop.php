<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Bootstrap;

use DateTimeImmutable;
use Middag\Framework\Kernel\Contract\MaintenanceGateInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * What the page and the worker of the standalone composition ask the gate
 * through, so both read a failure and an overdue maintenance the same way.
 *
 * @internal
 */
final class MaintenanceStop
{
    /** The seconds a client waits before it tries again, when no end is declared. */
    private const int RETRY_AFTER = 300;

    private bool $told = false;

    public function __construct(
        private readonly MaintenanceGateInterface $gate,
        private readonly ?LoggerInterface $logger = null,
    ) {}

    /**
     * A gate that cannot answer counts as under maintenance.
     */
    public function active(): bool
    {
        try {
            if (!$this->gate->isUnderMaintenance()) {
                $this->told = false;

                return false;
            }

            $until = $this->gate instanceof FileMaintenanceGate ? $this->gate->until() : null;

            if (!$this->told && $until instanceof DateTimeImmutable && $until->getTimestamp() < time()) {
                $this->told = true;
                $this->logger?->warning('The maintenance is past its declared end, {until}, and goes on until it is turned off.', ['until' => $until->format(DATE_ATOM)]);
            }
        } catch (Throwable $throwable) {
            $this->logger?->error('The maintenance gate could not answer; the application stands down.', ['exception' => $throwable]);
        }

        return true;
    }

    public function retryAfter(): int
    {
        $until = $this->gate instanceof FileMaintenanceGate ? $this->gate->until() : null;
        $left = $until instanceof DateTimeImmutable ? $until->getTimestamp() - time() : 0;

        return $left > 0 ? $left : self::RETRY_AFTER;
    }
}
