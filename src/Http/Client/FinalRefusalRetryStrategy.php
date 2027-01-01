<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Client;

use Symfony\Component\HttpClient\Response\AsyncContext;
use Symfony\Component\HttpClient\Retry\RetryStrategyInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Throwable;

/**
 * The caller's retry strategy, with two limits that it cannot lift.
 *
 * A destination the guard refused is never asked again, nor is an answer that was
 * too large: the outcome would be the same, and the other system would get the
 * request once per attempt.
 *
 * The wait before an attempt has an end. A wait that does not fit in what is
 * left of the call (`max_duration`), or that is longer than
 * {@see self::LONGEST_WAIT} when the call has no such limit, is not made: the
 * caller gets the answer that arrived, with the `Retry-After` of the other
 * system, and decides when to come back.
 *
 * @internal
 */
final readonly class FinalRefusalRetryStrategy implements RetryStrategyInterface
{
    /** In seconds. */
    public const int LONGEST_WAIT = 30;

    public function __construct(private RetryStrategyInterface $strategy) {}

    public function shouldRetry(AsyncContext $context, ?string $responseContent, ?TransportExceptionInterface $exception): ?bool
    {
        for ($cause = $exception; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
            if ($cause instanceof RefusedDestinationException || $cause instanceof AnswerTooLargeException) {
                return false;
            }
        }

        $shouldRetry = $this->strategy->shouldRetry($context, $responseContent, $exception);

        if (true === $shouldRetry) {
            $wait = self::retryAfter($context) ?? $this->strategy->getDelay($context, $responseContent, $exception) / 1000;
            $shouldRetry = $wait <= self::timeLeft($context);
        }

        if (false === $shouldRetry && $exception instanceof TransportExceptionInterface && 0 === $context->getStatusCode()) {
            // The failure goes to the caller. A silence becomes one only in this layer, so the guard has not said what it means.
            throw LostAnswer::failure((string) $context->getInfo('http_method'), $exception, $context);
        }

        return $shouldRetry;
    }

    public function getDelay(AsyncContext $context, ?string $responseContent, ?TransportExceptionInterface $exception): int
    {
        return min($this->strategy->getDelay($context, $responseContent, $exception), self::LONGEST_WAIT * 1000);
    }

    /**
     * The seconds that the other system asks to wait, which win over the delay
     * of the strategy in `RetryableHttpClient`.
     */
    private static function retryAfter(AsyncContext $context): ?float
    {
        $after = $context->getHeaders()['retry-after'][0] ?? null;

        if (null === $after) {
            return null;
        }

        if (is_numeric($after)) {
            return 0 > $after ? null : (float) $after;
        }

        $time = strtotime($after);

        return false === $time ? null : (float) max(0, $time - time());
    }

    /**
     * The seconds this call may still wait. The limit of the attempt that ended
     * is what the earlier ones left of the whole, counted from before its own
     * wait, which `total_time` leaves out: so the clock says what passed.
     */
    private static function timeLeft(AsyncContext $context): float
    {
        $response = $context->getResponse();
        $limit = (float) $response->getInfo('max_duration');

        if (0.0 >= $limit) {
            return (float) self::LONGEST_WAIT;
        }

        $start = (float) $response->getInfo('start_time');
        $passed = (float) $response->getInfo('total_time');

        return $limit - (0.0 < $start ? max($passed, microtime(true) - $start) : $passed);
    }
}
