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
use Symfony\Component\HttpClient\Retry\RetryStrategyInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Throwable;

/**
 * The caller's retry strategy, except that a destination the guard refused is
 * never asked again: the answer would be the same, and the server that sent the
 * redirect would get the request once per attempt.
 *
 * @internal
 */
final readonly class FinalRefusalRetryStrategy implements RetryStrategyInterface
{
    public function __construct(private RetryStrategyInterface $strategy) {}

    public function shouldRetry(AsyncContext $context, ?string $responseContent, ?TransportExceptionInterface $exception): ?bool
    {
        for ($cause = $exception; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
            if ($cause instanceof RefusedDestinationException) {
                return false;
            }
        }

        return $this->strategy->shouldRetry($context, $responseContent, $exception);
    }

    public function getDelay(AsyncContext $context, ?string $responseContent, ?TransportExceptionInterface $exception): int
    {
        return $this->strategy->getDelay($context, $responseContent, $exception);
    }
}
