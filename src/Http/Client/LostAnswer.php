<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Client;

use Symfony\Component\HttpClient\Response\AsyncContext;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Throwable;

/**
 * Tells a write that may have arrived from a call that failed, for the layers
 * that see the failure: {@see GuardedHttpClient}, and the retry around it.
 *
 * @internal
 */
final class LostAnswer
{
    /**
     * The failure to throw for a call that got no status: an
     * {@see UnknownOutcomeException} when it is a write that may have arrived,
     * and the same failure otherwise.
     */
    public static function failure(string $method, TransportExceptionInterface $failure, AsyncContext $context): TransportExceptionInterface
    {
        if (\in_array($method, LimitedRetryHttpClient::READS, true) || UnknownOutcomeException::isCauseOf($failure)) {
            return $failure;
        }

        for ($cause = $failure; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
            if ($cause instanceof RefusedDestinationException) {
                return $failure;
            }
        }

        return self::mayHaveArrived($context) ? new UnknownOutcomeException($failure) : $failure;
    }

    /**
     * Whether the request may have left, by what the transport reports. With
     * curl it did when bytes of it were sent and the TLS of a new connection was
     * ready: before that, the bytes are of a proxy. The other transports report
     * only the connection, and one that reports nothing leaves the doubt.
     */
    private static function mayHaveArrived(AsyncContext $context): bool
    {
        $sent = $context->getInfo('request_size');

        if (null !== $sent) {
            return 0 < $sent && (0 < $context->getInfo('appconnect_time_us') || 0 === (int) $context->getInfo('connect_time_us'));
        }

        $connected = $context->getInfo('connect_time');

        return null === $connected || 0.0 < (float) $connected;
    }
}
