<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Cache\Internal;

use Psr\Cache\InvalidArgumentException;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Stringable;
use Throwable;

use function array_column;
use function in_array;
use function is_scalar;
use function str_starts_with;
use function strtr;
use function trigger_error;

/**
 * Hears a pool of Symfony say that its backend failed.
 *
 * Such a pool catches the exception of its backend, answers as if the entry
 * were absent, and tells the exception to its logger. That is the only place
 * where the failure is seen, so this logger stands before the one of the pool
 * and hands every message on.
 *
 * What an adapter says by it: an exception told here pauses the whole pool. A
 * clearing that answers false and tells no exception was refused alone: the pool
 * goes on, and only that clearing is tried again ({@see FailurePause}).
 *
 * @internal
 */
final class FailureListener extends AbstractLogger
{
    /** How `AbstractAdapter` begins the message about a value that was not kept. */
    private const string NOT_KEPT = 'Failed to save key ';

    public function __construct(
        private readonly FailurePause $pause,
        private readonly ?LoggerInterface $logger,
    ) {}

    /**
     * @param mixed                $level
     * @param array<string, mixed> $context
     */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $exception = $context['exception'] ?? null;

        if ($exception instanceof Throwable && !$this->isAboutOneEntry($exception)) {
            str_starts_with((string) $message, self::NOT_KEPT) ? $this->pause->refused() : $this->pause->failed();
        }

        if ($this->logger instanceof LoggerInterface) {
            $this->logger->log($level, $message, $context);

            return;
        }

        // What a pool of Symfony does when it has no logger.
        $replace = [];

        foreach ($context as $name => $value) {
            if (is_scalar($value)) {
                $replace['{' . $name . '}'] = (string) $value;
            }
        }

        @trigger_error(strtr((string) $message, $replace), E_USER_WARNING);
    }

    /**
     * An entry that cannot be read back, such as one of a class that is gone,
     * counts as absent by itself. The pool answered, and the others are fine.
     */
    private function isAboutOneEntry(Throwable $exception): bool
    {
        return $exception instanceof InvalidArgumentException
            || in_array('unmarshall', array_column($exception->getTrace(), 'function'), true);
    }
}
