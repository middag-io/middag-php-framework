<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Retry;

use Middag\Framework\Bus\Command\CommandWorker;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\RecoverableExceptionInterface;
use Symfony\Component\Messenger\Exception\UnrecoverableExceptionInterface;
use Throwable;

/**
 * Reads a handler failure the way symfony/messenger's
 * `SendFailedMessageForRetryListener` does, before any retry policy is asked.
 *
 * - A {@see RecoverableExceptionInterface} always retries, whatever the
 *   attempt count, and may carry its own retry delay.
 * - An {@see UnrecoverableExceptionInterface} never retries.
 * - A {@see HandlerFailedException} retries when one wrapped exception is
 *   recoverable, and never retries when every wrapped exception is
 *   unrecoverable; otherwise the policy decides.
 *
 * Used by {@see CommandWorker}.
 *
 * @internal
 */
final class FailureClassifier
{
    /**
     * True: retry regardless of the policy. False: never retry. Null: ask the
     * retry policy.
     */
    public static function forcedRetry(Throwable $e): ?bool
    {
        if ($e instanceof RecoverableExceptionInterface) {
            return true;
        }

        if ($e instanceof HandlerFailedException) {
            $allUnrecoverable = true;

            foreach ($e->getWrappedExceptions() as $nested) {
                if ($nested instanceof RecoverableExceptionInterface) {
                    return true;
                }

                if (!$nested instanceof UnrecoverableExceptionInterface) {
                    $allUnrecoverable = false;

                    break;
                }
            }

            if ($allUnrecoverable) {
                return false;
            }
        }

        if ($e instanceof UnrecoverableExceptionInterface) {
            return false;
        }

        return null;
    }

    /**
     * The retry delay, in milliseconds, a recoverable exception asks for, or
     * null to use the policy's. With several wrapped recoverable exceptions,
     * the shortest delay wins.
     */
    public static function retryDelay(Throwable $e): ?int
    {
        $delay = null;

        if ($e instanceof RecoverableExceptionInterface && method_exists($e, 'getRetryDelay')) {
            $delay = self::nonNegativeOrNull($e->getRetryDelay());
        }

        if ($e instanceof HandlerFailedException) {
            foreach ($e->getWrappedExceptions() as $nested) {
                if (!$nested instanceof RecoverableExceptionInterface || !method_exists($nested, 'getRetryDelay')) {
                    continue;
                }

                $nestedDelay = self::nonNegativeOrNull($nested->getRetryDelay());

                if ($nestedDelay !== null && $nestedDelay < ($delay ?? PHP_INT_MAX)) {
                    $delay = $nestedDelay;
                }
            }
        }

        return $delay;
    }

    /**
     * The exception the handler threw: a {@see HandlerFailedException} (the
     * bus wraps every handler failure in one) is unwrapped to its first
     * wrapped exception, nested buses included. This is what the retry policy
     * and the attempt store receive.
     */
    public static function cause(Throwable $e): Throwable
    {
        while ($e instanceof HandlerFailedException) {
            $wrapped = $e->getWrappedExceptions();
            $inner = $wrapped === [] ? $e->getPrevious() : reset($wrapped);

            if (!$inner instanceof Throwable) {
                break;
            }

            $e = $inner;
        }

        return $e;
    }

    private static function nonNegativeOrNull(mixed $delay): ?int
    {
        return is_int($delay) && $delay >= 0 ? $delay : null;
    }
}
