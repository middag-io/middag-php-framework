<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Logging;

use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Stringable;
use Throwable;

/**
 * PSR-3 decorator that swallows any throwable from the wrapped logger, so a
 * failing log handler never replaces the response of the request that was
 * being logged, nor stops the work of a service.
 *
 * The line that was lost leaves a short one in the PHP error log: an empty log
 * would read as if nothing had happened.
 *
 * @api
 */
final class FailSafeLogger extends AbstractLogger
{
    public function __construct(
        private readonly LoggerInterface $inner,
    ) {}

    /**
     * @param mixed[] $context
     */
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        try {
            $this->inner->log($level, $message, $context);
        } catch (Throwable $throwable) {
            // The work matters more than the log line.
            self::tellOfLostLine($level, $throwable);
        }
    }

    /**
     * Only the level and the class of the failure: the text of the record, or
     * the one of the failure, may hold what the log would have hidden.
     *
     * @internal
     */
    public static function tellOfLostLine(mixed $level, Throwable $failure): void
    {
        error_log(sprintf('[log] A line of level "%s" was not written: %s.', is_scalar($level) ? $level : get_debug_type($level), $failure::class));
    }
}
