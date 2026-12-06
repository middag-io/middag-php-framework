<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Runtime\Fixture\Guarantees;

use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Stringable;

/**
 * A logger decorator that forwards every record to the logger it wraps.
 *
 * @internal
 */
final class LoggerDecorator extends AbstractLogger
{
    public function __construct(
        private readonly LoggerInterface $inner,
    ) {}

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->inner->log($level, $message, $context);
    }
}
