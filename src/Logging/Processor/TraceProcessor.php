<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Logging\Processor;

use Middag\Framework\Logging\Formatter\MiddagLineFormatter;
use Middag\Framework\Logging\LogTrace;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Puts what {@see LogTrace} says under `extra.trace`. {@see MiddagLineFormatter}
 * writes it at the end of the line.
 *
 * @api
 */
final readonly class TraceProcessor implements ProcessorInterface
{
    public function __construct(private LogTrace $trace) {}

    public function __invoke(LogRecord $record): LogRecord
    {
        $record->extra['trace'] = $this->trace->of($record->message, $record->context);

        return $record;
    }
}
