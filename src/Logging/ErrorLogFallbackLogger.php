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

use Psr\Log\AbstractLogger;
use Stringable;
use Throwable;

/**
 * Zero-dependency PSR-3 fallback that writes to the PHP error log — the lowest
 * common denominator available on every host and CLI/cron path. Bind it to the
 * container when no richer logger is wired yet.
 *
 * This is NOT the canonical logging path. The canonical channel path is
 * {@see LoggerFactory::forChannel()} (Monolog + rotating file handler); host
 * adapters extend that same base by choosing their `(module, channel)`
 * destinations. This class only covers the bootstrap window and hosts where no
 * factory is wired ({@see LoggerFactory} otherwise hands out a `NullLogger`
 * when logging is disabled).
 *
 * Context values are interpolated into `{placeholders}` per PSR-3; leftover
 * context is appended as JSON so no data is silently dropped. A value that throws
 * while it is written becomes a neutral marker, and the rest is written.
 *
 * @api
 */
final class ErrorLogFallbackLogger extends AbstractLogger
{
    public function __construct(
        private readonly string $channel = 'app',
    ) {}

    /**
     * @param mixed[] $context
     */
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $text = UnreadableValue::text($message);

        try {
            $line = $this->line($text, $context);
        } catch (Throwable) {
            $line = $this->line($text, UnreadableValue::replaceIn($context));
        }

        error_log(sprintf('[%s.%s] %s', $this->channel, (string) $level, $this->oneLine($line)));
    }

    /**
     * Line breaks and control characters are written as text, so what someone
     * typed stays inside its own line. Unicode line breaks count too: some log
     * viewers split on them.
     */
    private function oneLine(string $line): string
    {
        $escaped = preg_replace_callback(
            '/[\x00-\x08\x0A-\x1F\x7F]/',
            static fn (array $found): string => match ($found[0]) {
                "\n" => '\n',
                "\r" => '\r',
                default => sprintf('\x%02X', \ord($found[0])),
            },
            $line,
        ) ?? '';

        return str_replace(["\u{2028}", "\u{2029}", "\u{0085}"], ['\u2028', '\u2029', '\u0085'], $escaped);
    }

    /**
     * @param mixed[] $context
     */
    private function line(string $text, array $context): string
    {
        $leftover = $context;

        foreach ($context as $key => $value) {
            $placeholder = '{' . $key . '}';

            if (!str_contains($text, $placeholder)) {
                continue;
            }

            $text = str_replace($placeholder, $this->stringify($value), $text);
            unset($leftover[$key]);
        }

        if ($leftover !== []) {
            $encoded = json_encode($leftover, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            $text .= ' ' . ($encoded === false ? '[context unserializable]' : $encoded);
        }

        return $text;
    }

    private function stringify(mixed $value): string
    {
        // PHP 8.5 warns when it makes this text by itself.
        if (\is_float($value) && is_nan($value)) {
            return 'NAN';
        }

        if ($value === null || \is_scalar($value) || $value instanceof Stringable) {
            return (string) $value;
        }

        $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return $encoded === false ? get_debug_type($value) : $encoded;
    }
}
