<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\EventListener;

use DateTimeImmutable;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\RateLimiter\Storage\CacheStorage;

/**
 * The global per-client rate limit of the standalone composition (FW-025,
 * Rate limiter), on `kernel.request` at 252, for the main request only.
 *
 * The key is `Request::getClientIp()` (so it follows the trusted proxies), or
 * `unknown`; an IPv6 address is reduced to its /64 prefix. A refused request
 * throws `TooManyRequestsHttpException` with the whole seconds until the
 * limiter frees a slot, never less than 1, which the error layer renders as a
 * 429 with `Retry-After`.
 *
 * @internal
 */
final readonly class RateLimitListener
{
    public function __construct(private RateLimiterFactoryInterface $limiter) {}

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 252)]
    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $ip = $event->getRequest()->getClientIp();
        $key = null === $ip ? 'unknown' : (str_contains($ip, ':') ? IpUtils::anonymize($ip, 0, 8) : $ip);

        $limit = $this->limiter->create($key)->consume();

        if ($limit->isAccepted()) {
            return;
        }

        $wait = $limit->getRetryAfter()->getTimestamp() - (new DateTimeImmutable())->getTimestamp();

        throw new TooManyRequestsHttpException(max(1, $wait), 'Too many requests.');
    }

    /**
     * The sliding-window factory over a cache pool, as the composition builds it.
     * The limiter id carries the policy, so a changed policy starts a fresh count.
     */
    public static function createFactory(int $limit, string $interval, CacheItemPoolInterface $pool): RateLimiterFactory
    {
        return new RateLimiterFactory(
            ['id' => sprintf('middag_http_%d_%s', $limit, substr(hash('xxh128', $interval), 0, 8)), 'policy' => 'sliding_window', 'limit' => $limit, 'interval' => $interval],
            new CacheStorage($pool),
        );
    }
}
