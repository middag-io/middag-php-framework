<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Logging\Processor;

use Middag\Framework\Logging\Formatter\MiddagLineFormatter;
use Middag\Framework\Logging\LogTrace;
use Middag\Framework\Logging\TraceLogger;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Puts what {@see LogTrace} says under `extra.trace`. {@see MiddagLineFormatter}
 * writes it at the end of the line. A field of the code with a name of the trace
 * leaves the line, as in {@see TraceLogger}.
 *
 * @api
 */
final readonly class TraceProcessor implements ProcessorInterface
{
    public function __construct(private LogTrace $trace) {}

    public function __invoke(LogRecord $record): LogRecord
    {
        $record->extra['trace'] = $this->trace->of($record->message, $record->context);

        return $record->with(context: LogTrace::withoutItsNames($record->message, $record->context));
    }
}
