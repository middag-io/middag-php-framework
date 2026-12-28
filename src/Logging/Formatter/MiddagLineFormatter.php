<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Logging\Formatter;

use Middag\Framework\Logging\Processor\TraceProcessor;
use Middag\Framework\Logging\UnreadableValue;
use Monolog\Formatter\LineFormatter;
use Monolog\LogRecord;
use Throwable;

/**
 * Stable line format kept compatible with external log parsers
 * (datetime/origin/actor/level regex) so existing tooling keeps parsing
 * without changes.
 *
 * Shape: `[datetime] [origin] [actor] LEVEL: message {context-json}`
 *
 * What a {@see TraceProcessor} left in the record comes after all of that, as one
 * more JSON object: `... LEVEL: message {context-json} {trace-json}`. The part
 * before it is the one of a line with no trace, byte by byte.
 *
 * A value that throws while it is written becomes a neutral marker, and the
 * rest of the line is written.
 *
 * @api
 */
final class MiddagLineFormatter extends LineFormatter
{
    public const string MIDDAG_FORMAT = "[%datetime%] [%extra.origin%] [%extra.actor%] %level_name%: %message%%context%\n";

    public function __construct()
    {
        parent::__construct(
            format: self::MIDDAG_FORMAT,
            dateFormat: 'Y-m-d H:i:s',
            allowInlineLineBreaks: false,
            ignoreEmptyContextAndExtra: true,
        );
    }

    public function format(LogRecord $record): string
    {
        $line = $this->line($record);
        $trace = $record->extra['trace'] ?? null;

        if (!is_array($trace)) {
            return $line;
        }

        $json = json_encode($trace, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return $json === false ? $line : substr($line, 0, -1) . ' ' . $json . "\n";
    }

    private function line(LogRecord $record): string
    {
        try {
            return parent::format($record);
        } catch (Throwable) {
            return parent::format($record->with(
                context: UnreadableValue::replaceIn($record->context),
                extra: UnreadableValue::replaceIn($record->extra),
            ));
        }
    }
}
