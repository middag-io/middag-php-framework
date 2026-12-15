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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Inertia configuration of one plugin, as one immutable value.
 *
 * {@see InertiaRequestListener} is its only reader and the only writer of the
 * process-wide Inertia state: on the main request it resets the three
 * configuration classes, flushes the shared props and writes every field of
 * this value, so a field this plugin does not set is never inherited from
 * another plugin that wrote before it in the same process.
 *
 * Either the version or the bundle path decides the build part of the
 * Inertia version; with both null it is `"dev"`. The version itself is
 * `{contract}.{build}` ({@see InertiaVersionManager::getVersion()}).
 *
 * The shared props are not part of this value: each one comes from a service
 * that implements {@see SharedPropsProviderInterface}. The two closures here
 * are the plugin's adapters to its host (how a route name becomes a URL, how
 * the first-visit HTML is rendered): they are settings of the protocol, read
 * by the adapter and the factory, not props of the page.
 *
 * Both closures receive the current request, the main request the listener
 * serves, as their last argument: `urlGenerator($route, $parameters, $request)`
 * and `htmlBootstrap($page, $json, $attribute, $request)`. A closure reads a
 * service through its own `use` list, never through the container.
 *
 * @api
 */
final readonly class InertiaConfiguration
{
    /**
     * @param null|Closure(string, array<string, mixed>, Request): string           $urlGenerator
     * @param null|Closure(array<string, mixed>, string, string, Request): Response $htmlBootstrap
     */
    public function __construct(
        public ?string $version = null,
        public ?string $bundlePath = null,
        public ?Closure $urlGenerator = null,
        public ?Closure $htmlBootstrap = null,
        public string $appId = 'app',
    ) {}
}
