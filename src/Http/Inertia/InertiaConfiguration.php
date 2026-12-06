<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Inertia;

use Closure;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Inertia configuration of one product, as one immutable value.
 *
 * {@see InertiaRequestListener} is its only reader and the only writer of the
 * process-wide Inertia state: on the main request it resets the three
 * configuration classes, flushes the shared props and writes every field of
 * this value, so a field this product does not set is never inherited from
 * another product that wrote before it in the same process.
 *
 * Either the version or the bundle path decides the asset version; with both
 * null it is `"dev"`. The shared props are closures, resolved when a page is
 * built.
 *
 * Every closure receives the current request, the main request the listener
 * serves, as its last argument: `urlGenerator($route, $parameters, $request)`,
 * `htmlBootstrap($page, $json, $attribute, $request)` and `sharedProp($request)`.
 * A closure reads a service through its own `use` list, never through the
 * container.
 *
 * @api
 */
final readonly class InertiaConfiguration
{
    /** @var array<string, Closure(Request): mixed> */
    public array $sharedProps;

    /**
     * @param null|Closure(string, array<string, mixed>, Request): string           $urlGenerator
     * @param null|Closure(array<string, mixed>, string, string, Request): Response $htmlBootstrap
     * @param array<array-key, mixed>                                               $sharedProps   a `Closure(Request): mixed` per prop name
     *
     * @throws InvalidArgumentException when a shared prop is not a closure or has an empty key
     */
    public function __construct(
        public ?string $version = null,
        public ?string $bundlePath = null,
        public ?Closure $urlGenerator = null,
        public ?Closure $htmlBootstrap = null,
        public string $appId = 'app',
        array $sharedProps = [],
    ) {
        $props = [];

        foreach ($sharedProps as $key => $value) {
            if (!is_string($key) || '' === $key || !$value instanceof Closure) {
                throw new InvalidArgumentException('An Inertia shared prop needs a non-empty string key and a Closure value.');
            }

            $props[$key] = $value;
        }

        $this->sharedProps = $props;
    }
}
