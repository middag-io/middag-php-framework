<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Response;

use Closure;
use DateTimeImmutable;
use LogicException;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\Cache;

/**
 * Applies the HTTP cache headers declared by Symfony's `#[Cache]` attribute on a
 * controller action to the built {@see Response}, the way Symfony's
 * `CacheAttributeListener` does on `kernel.response`.
 *
 * The framework's PSR-15 kernel does not run Symfony's HttpKernel event cycle,
 * so Symfony's own listener never fires. This applier reads every `#[Cache]` on
 * the controller class and then on the action (class first, as Symfony's
 * `ControllerEvent::getAttributes()` orders them) and, for a cacheable status:
 *
 * - fills `s-maxage`, `max-age`, `max-stale`, `stale-while-revalidate`,
 *   `stale-if-error` and `Expires` only when the controller did not set them,
 *   the nearest attribute (the action's) winning;
 * - adds `must-revalidate`;
 * - adds the attribute's `vary` only when the controller's response does not
 *   vary already (the kernel's own `X-Inertia` entry does not count);
 * - sets `public`/`private` only when the controller set neither, and adds or
 *   removes `no-store` as `noStore` says.
 *
 * The expression-backed arguments (`etag`, `lastModified`, and a condition other
 * than the default) need Symfony's ExpressionLanguage and the arguments event
 * the kernel does not run, so {@see self::attributes()} refuses them with a
 * {@see LogicException} instead of ignoring them.
 *
 * @internal
 */
final class CacheHeaderApplier
{
    /** Statuses Symfony's listener also treats as cacheable. */
    private const array CACHEABLE_STATUSES = [200, 203, 300, 301, 302, 304, 404, 410];

    /**
     * Every `#[Cache]` declared for the action: the class's, then the method's.
     *
     * @return list<Cache>
     *
     * @throws LogicException when an attribute uses an argument the kernel cannot honour
     */
    public static function attributes(object|string $controller, string $method): array
    {
        $attributes = [];

        // An action answered by __call has no method to carry attributes.
        $declared = [
            ...(new ReflectionClass($controller))->getAttributes(Cache::class),
            ...(method_exists($controller, $method) ? (new ReflectionMethod($controller, $method))->getAttributes(Cache::class) : []),
        ];

        foreach ($declared as $attribute) {
            $cache = $attribute->newInstance();
            self::refuseUnsupported($cache, $controller, $method);
            $attributes[] = $cache;
        }

        return $attributes;
    }

    /**
     * Apply the attributes to the response.
     *
     * @param list<Cache> $attributes as returned by {@see self::attributes()}
     * @param bool        $hasVary    whether the response varied before the kernel
     *                                added its own entries; the attribute's `vary`
     *                                is then left alone
     */
    public static function apply(array $attributes, Response $response, bool $hasVary): void
    {
        if ($attributes === [] || !in_array($response->getStatusCode(), self::CACHEABLE_STATUSES, true)) {
            return;
        }

        $headers = $response->headers;
        $setByController = static fn (string $directive): bool => array_key_exists($directive, self::cacheControl($response));

        foreach (array_reverse($attributes) as $cache) {
            if ($cache->smaxage !== null && !$setByController('s-maxage')) {
                $response->setSharedMaxAge(self::toSeconds($cache->smaxage));
            }

            if ($cache->mustRevalidate) {
                $headers->addCacheControlDirective('must-revalidate');
            }

            if ($cache->maxage !== null && !$setByController('max-age')) {
                $response->setMaxAge(self::toSeconds($cache->maxage));
            }

            if ($cache->maxStale !== null && !$setByController('max-stale')) {
                $headers->addCacheControlDirective('max-stale', (string) self::toSeconds($cache->maxStale));
            }

            if ($cache->staleWhileRevalidate !== null && !$setByController('stale-while-revalidate')) {
                $headers->addCacheControlDirective('stale-while-revalidate', (string) self::toSeconds($cache->staleWhileRevalidate));
            }

            if ($cache->staleIfError !== null && !$setByController('stale-if-error')) {
                $headers->addCacheControlDirective('stale-if-error', (string) self::toSeconds($cache->staleIfError));
            }

            if ($cache->expires !== null && !$headers->has('Expires')) {
                $response->setExpires(new DateTimeImmutable('@' . strtotime($cache->expires, time())));
            }

            if (!$hasVary && $cache->vary !== []) {
                $response->setVary($cache->vary, false);
            }

            // Re-read on every pass, as Symfony 8 does: the method's attribute
            // runs first, so a public/private it sets is kept, while the
            // class's no-store, written last, wins.
            $visibilitySet = is_bool($cache->public) && ($setByController('public') || $setByController('private'));

            if ($cache->public === true && !$visibilitySet) {
                $response->setPublic();
            }

            if ($cache->public === false && !$visibilitySet) {
                $response->setPrivate();
            }

            if ($cache->noStore === true) {
                $headers->addCacheControlDirective('no-store');
            }

            if ($cache->noStore === false) {
                $headers->removeCacheControlDirective('no-store');
            }
        }
    }

    /**
     * The Cache-Control directives set on the response itself, not the ones the
     * header bag computes for display (`no-cache, private` by default).
     *
     * @return array<string, mixed>
     */
    private static function cacheControl(Response $response): array
    {
        $read = Closure::bind(static fn (Response $response): array => $response->headers->cacheControl, null, $response->headers);

        return $read($response);
    }

    private static function refuseUnsupported(Cache $cache, object|string $controller, string $method): void
    {
        $vars = get_object_vars($cache);
        $unsupported = [];

        if (($vars['etag'] ?? null) !== null) {
            $unsupported[] = 'etag';
        }

        if (($vars['lastModified'] ?? null) !== null) {
            $unsupported[] = 'lastModified';
        }

        if (array_key_exists('if', $vars) && $vars['if'] !== true) {
            $unsupported[] = 'if';
        }

        if ($unsupported === []) {
            return;
        }

        throw new LogicException(sprintf(
            "#[Cache] on %s::%s() uses %s, which needs Symfony's ExpressionLanguage and is not supported by the kernel; set the header in the controller instead.",
            is_object($controller) ? $controller::class : $controller,
            $method,
            implode(', ', $unsupported),
        ));
    }

    /**
     * Seconds for an integer, a numeric string or a relative time ("1 day"),
     * ignoring daylight saving changes as Symfony's listener does.
     */
    private static function toSeconds(int|string $time): int
    {
        if (is_numeric($time)) {
            return (int) $time;
        }

        $now = time();
        $then = (int) strtotime($time, $now);

        return $then - $now + idate('Z', $then) - idate('Z', $now);
    }
}
