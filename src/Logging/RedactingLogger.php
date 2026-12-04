<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Logging;

use Middag\Framework\Logging\Contract\SecretRedactorInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Stringable;

/**
 * PSR-3 decorator that runs the context of every record through a
 * {@see SecretRedactorInterface} before it reaches the wrapped logger, so a
 * record with `password` or `token` in its context never reaches the inner
 * logger with the value.
 *
 * The message goes through unchanged: it is a fixed template and the values
 * travel in the context. With no inner logger the record is dropped, which is
 * what an `ErrorListener` with no logger does.
 *
 * @api
 */
final class RedactingLogger extends AbstractLogger
{
    public function __construct(
        private readonly ?LoggerInterface $inner,
        private readonly SecretRedactorInterface $redactor,
    ) {}

    /**
     * @param mixed[] $context
     */
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $this->inner?->log($level, $message, $this->redactor->redact($context));
    }
}
