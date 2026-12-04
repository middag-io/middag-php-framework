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

use Error;
use Exception;
use Middag\Framework\Logging\Contract\SecretRedactorInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use ReflectionProperty;
use Stringable;
use Throwable;

/**
 * PSR-3 decorator that runs every record through a
 * {@see SecretRedactorInterface} before it reaches the wrapped logger:
 *
 * - the context, so a record with `password` or `token` in its context never
 *   reaches the inner logger with the value;
 * - the message: each `key=value`, `key: value` or `"key":"value"` pair in it
 *   is given to the redactor as a one-entry context, and the value is replaced
 *   when the redactor replaces it. Symfony's `ErrorListener` puts the
 *   exception message in the log message, so a secret in an exception message
 *   is redacted there;
 * - the throwable in `context['exception']` and each of its previous
 *   throwables lose the `args` of every frame of their trace, so a logged trace
 *   carries no argument values whatever `zend.exception_ignore_args` says. The
 *   throwable is the same object, with `file`, `line`, `class`, `type` and
 *   `function` kept in each frame.
 *
 * With no inner logger the record is dropped, which is what an
 * `ErrorListener` with no logger does.
 *
 * @api
 */
final class RedactingLogger extends AbstractLogger
{
    /**
     * A `key` followed by `=` or `:`; the value is read by a lookahead, so the
     * value of one pair can hold the key of the next (`failed: password=x`).
     */
    private const string PAIR = '/(?<![\w\\\.-])(?<key>["\']?[A-Za-z_][\w.-]*["\']?)\s*[=:]\s*(?=(?<value>"[^"]*"|\'[^\']*\'|[^\s,;&"\'<>(){}\[\]]+))/';

    public function __construct(
        private readonly ?LoggerInterface $inner,
        private readonly SecretRedactorInterface $redactor,
    ) {}

    /**
     * @param mixed[] $context
     */
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        if (!$this->inner instanceof LoggerInterface) {
            return;
        }

        $exception = $context['exception'] ?? null;

        if ($exception instanceof Throwable) {
            $this->stripArguments($exception);
        }

        $this->inner->log($level, $this->redactMessage((string) $message), $this->redactor->redact($context));
    }

    private function redactMessage(string $message): string
    {
        if (preg_match_all(self::PAIR, $message, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === 0) {
            return $message;
        }

        /** @var list<array{int, int, string}> $ranges offset, length, replacement; in order, never overlapping */
        $ranges = [];
        $covered = 0;

        foreach ($matches as $match) {
            [$value, $offset] = $match['value'];
            $key = trim($match['key'][0], '"\'');
            $redacted = $this->redactor->redact([$key => $value])[$key] ?? $value;

            // A value inside a value already replaced is gone with it.
            if ($redacted === $value || $offset < $covered) {
                continue;
            }

            $ranges[] = [$offset, strlen($value), is_scalar($redacted) ? (string) $redacted : '[REDACTED]'];
            $covered = $offset + strlen($value);
        }

        foreach (array_reverse($ranges) as [$offset, $length, $replacement]) {
            $message = substr_replace($message, $replacement, $offset, $length);
        }

        return $message;
    }

    /**
     * Removes the `args` of every frame of the throwable and of each previous
     * throwable. A throwable is an `Exception` or an `Error`, which declare the
     * private `trace` property.
     */
    private function stripArguments(Throwable $throwable): void
    {
        $seen = [];

        for ($current = $throwable; $current instanceof Throwable && !isset($seen[spl_object_id($current)]); $current = $current->getPrevious()) {
            $seen[spl_object_id($current)] = true;

            $property = new ReflectionProperty($current instanceof Exception ? Exception::class : Error::class, 'trace');
            $trace = $property->getValue($current);

            if (!is_array($trace)) {
                continue;
            }

            foreach ($trace as $index => $frame) {
                if (is_array($frame)) {
                    unset($frame['args']);
                    $trace[$index] = $frame;
                }
            }

            $property->setValue($current, $trace);
        }
    }
}
