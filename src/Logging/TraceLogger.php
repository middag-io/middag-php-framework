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

/**
 * PSR-3 decorator that gives each record what {@see LogTrace} says, as the last
 * field of the context, under `_trace`. A field of the code with a name of the
 * trace (`level`, `requestId`, `version` or `environment`) leaves the line, so
 * that nobody reads it as the one of the application. It goes inside {@see RedactingLogger}, which reads what the code
 * wrote.
 *
 * @api
 */
final class TraceLogger extends AbstractLogger
{
    /** The one field that belongs to the library. */
    public const string FIELD = '_trace';

    public function __construct(
        private readonly LoggerInterface $inner,
        private readonly LogTrace $trace,
    ) {}

    /**
     * @param mixed[] $context
     */
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        unset($context[self::FIELD]);
        $text = UnreadableValue::text($message);

        $this->inner->log($level, $text, LogTrace::withoutItsNames($text, $context) + [self::FIELD => $this->trace->of($text, $context)]);
    }
}
