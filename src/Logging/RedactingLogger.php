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
use Middag\Framework\Logging\Redactor\EndlessList;
use Middag\Framework\Logging\Redactor\SecretTextRedactor;
use Middag\Framework\Logging\Redactor\ThrowableTextRedactor;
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
 * - the text of each field, at any depth, which is read as the message is;
 * - the message: each `key=value`, `key: value` or `"key":"value"` pair in it
 *   is given to the redactor as a one-entry context, and the value is replaced
 *   when the redactor replaces it. What {@see SecretTextRedactor}
 *   knows by its shape is replaced too. Symfony's `ErrorListener` puts the
 *   exception message in the log message, so a secret in an exception message
 *   is redacted there. In a message that is not a fixed name, an e-mail address
 *   and a phone that starts with `+` are replaced too;
 * - the throwable in `context['exception']` and each of its previous
 *   throwables lose the `args` of every frame of their trace, so a logged trace
 *   carries no argument values whatever `zend.exception_ignore_args` says, with
 *   `file`, `line`, `class`, `type` and `function` kept in each frame;
 * - the message of each throwable in the context: when it holds a secret, the
 *   inner logger gets a copy of the throwable with the secret replaced, and the
 *   one of the application is not changed. Otherwise it gets the same object.
 *
 * A list that contains itself is written once, with a marker where it begins again.
 *
 * A value that throws while the inner logger writes it becomes a neutral marker,
 * and the record is given to the inner logger again: the line is written, and
 * the caller gets no exception. Any other failure of the inner logger reaches the
 * caller; {@see FailSafeLogger} is the decorator that keeps it from them.
 *
 * With no inner logger the record is dropped, which is what an
 * `ErrorListener` with no logger does.
 *
 * @api
 */
final class RedactingLogger extends AbstractLogger
{
    private readonly SecretTextRedactor $text;

    private readonly ThrowableTextRedactor $throwables;

    public function __construct(
        private readonly ?LoggerInterface $inner,
        private readonly SecretRedactorInterface $redactor,
    ) {
        $this->text = new SecretTextRedactor($redactor);
        $this->throwables = new ThrowableTextRedactor($redactor);
    }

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

        $text = $this->text->redactMessage(UnreadableValue::text($message));
        $context = $this->throwables->redactContext($this->redactor->redact(EndlessList::end($context)));

        try {
            $this->inner->log($level, $text, $context);
        } catch (Throwable $throwable) {
            $readable = UnreadableValue::replaceIn($context);

            // Every value can be read: what failed is the logger, not the record.
            if ($readable === $context) {
                throw $throwable;
            }

            $this->inner->log($level, $text, $readable);
        }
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
