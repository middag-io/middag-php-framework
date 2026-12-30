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
use Middag\Framework\Http\EventListener\InertiaResponseListener;
use Middag\Framework\Http\Routing\RouterUrlResolver;
use Middag\Ui\Action\ActionTarget;
use Middag\Ui\Envelope\Contract\ContractEnvelopeInterface;
use Middag\Ui\Routing\Contract\UrlResolverInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Static facade that proxies Inertia rendering helpers.
 *
 * Platform-agnostic: consumes only protocol-side helpers
 * ({@see InertiaFactory}, {@see InertiaManager}, {@see InertiaVersionManager})
 * plus a host-supplied URL generator closure for {@see self::location()} and
 * {@see self::redirect()}. The Moodle/WP adapter wires the URL generator
 * during boot.
 *
 * Static by design — a deliberate exception to the framework's instance-based
 * service rule. The Inertia protocol is invariant (X-Inertia headers, JSON
 * props, asset version), so there is no alternative implementation to bind: all
 * host variability enters through the closures/setters here and on the helpers
 * above. The seam is configuration, not type substitution.
 *
 * The configuration methods are the documented host/adapter boot seam — a
 * standalone host wires them exactly as the Moodle/WP adapter does — so this is
 * part of the supported integration surface.
 *
 * @api
 */
final class InertiaAdapter
{
    /**
     * The one URL seam of the contract. A redirect of this adapter, the
     * navigation tree and an action all resolve a route through the same
     * object, so a host answers "where does this route live" once.
     */
    private static ?UrlResolverInterface $urlResolver = null;

    /**
     * Restore the default: no URL resolver.
     */
    public static function reset(): void
    {
        self::$urlResolver = null;
    }

    /**
     * Register the host-supplied URL resolver, the contract's URL seam.
     *
     * Give the same instance to whatever else resolves a route — the
     * navigation registry, a page author building an {@see ActionTarget}
     * — so they cannot drift apart.
     */
    public static function useUrlResolver(UrlResolverInterface $resolver): void
    {
        self::$urlResolver = $resolver;
    }

    /**
     * Register the host-supplied URL generator as a closure.
     *
     * Signature: `fn(string $route, array $params): string`, returning a
     * root-relative URL. This is the per-request form of
     * {@see self::useUrlResolver()}, not a second seam: it exists because a
     * host may need to bind the current request into the resolution, which the
     * contract's signature does not carry. The closure is wrapped and stored
     * as the same {@see UrlResolverInterface} the rest of the stack reads.
     *
     * @param Closure(string, array<string, mixed>): string $generator
     */
    public static function setUrlGenerator(Closure $generator): void
    {
        self::$urlResolver = new readonly class($generator) implements UrlResolverInterface {
            /** @param Closure(string, array<string, mixed>): string $generator */
            public function __construct(private Closure $generator) {}

            /** @param array<string, mixed> $params */
            public function url(string $route, array $params = []): string
            {
                return ($this->generator)($route, $params);
            }
        };
    }

    /**
     * Wire a Symfony route URL generator as the name → path resolver.
     *
     * The batteries-included default the framework never connected: instead of
     * each standalone host hand-rolling a fake closure, pass the Symfony
     * {@see UrlGeneratorInterface} built from the app's RouteCollection +
     * RequestContext and named routes ({@see self::redirect()},
     * {@see self::location()}, and `AbstractController::redirectToRoute()`)
     * resolve and fill `{param}` placeholders for free.
     */
    public static function useUrlGenerator(UrlGeneratorInterface $generator): void
    {
        self::$urlResolver = new RouterUrlResolver($generator);
    }

    /**
     * Build an Inertia page for the controller to return.
     *
     * Returns the {@see InertiaResponse} unconverted: the controller returns it
     * and {@see InertiaRequestListener::onView} of the plugin's own kernel turns
     * it into the HTTP response, only for the main request that listener
     * recorded. Any other request (a sub-request, a guest plugin) gets a
     * `LogicException` before the shared props are read, so a guest's page never
     * carries the serving plugin's props, identity, version or mount id. There
     * is no path that converts the page outside the listener.
     *
     * @param array<string, mixed> $props
     */
    public static function render(string $component, array $props = []): InertiaResponse
    {
        return InertiaFactory::render($component, $props);
    }

    /**
     * Build an Inertia page from a middag-io/ui contract envelope.
     *
     * The contract-driven counterpart to {@see self::render()}: hand it a
     * PageContract / Fragment instead of a component+props pair. See
     * {@see InertiaFactory::page()} for the bridge semantics. Like
     * {@see self::render()}, it returns the {@see InertiaResponse} unconverted
     * for {@see InertiaRequestListener::onView} to convert.
     *
     * @param array<string, mixed> $extraProps merged alongside the contract
     */
    public static function page(ContractEnvelopeInterface $contract, array $extraProps = []): InertiaResponse
    {
        return InertiaFactory::page($contract, $extraProps);
    }

    /**
     * Share a global prop accessible to all Inertia responses.
     */
    public static function share(string $key, mixed $value): void
    {
        InertiaManager::share($key, $value);
    }

    /**
     * Wrap a prop so its closure runs only on a partial reload.
     *
     * The Inertia v3 `optional()` helper: the callable never executes on a full
     * page load nor on a normal Inertia visit — the prop is simply absent. It
     * resolves once, only when its key is listed in `X-Inertia-Partial-Data` for
     * this component. Use it for expensive props the client fetches on demand.
     */
    public static function optional(Closure $callback): OptionalProp
    {
        return new OptionalProp($callback);
    }

    /**
     * Wrap a prop the client fetches automatically after mount (`defer`).
     *
     * The callable never runs on the initial response: the prop is absent and its
     * key is announced under the page object's `deferredProps[$group]`. The
     * Inertia client then fires one partial reload per group to resolve it.
     * Props sharing a `$group` are fetched together. With `$rescue = true`, a
     * resolution failure drops the prop (reported in `rescuedProps`) instead of
     * failing the request.
     */
    public static function defer(Closure $callback, string $group = 'default', bool $rescue = false): DeferProp
    {
        return new DeferProp($callback, $group, $rescue);
    }

    /**
     * Wrap a prop the client SHALLOW-merges into its current value (Inertia v3 `merge`).
     *
     * The value (or closure) resolves and is present on every render; the client
     * merges it on a follow-up partial reload instead of replacing — the basis for
     * "load more" / infinite-scroll feeds. Pass `$matchOn` keys so the client
     * dedupes array items by identity when appending a page rather than blindly
     * concatenating. A request may opt the key out for one response via the
     * `X-Inertia-Reset` header (the client then replaces).
     *
     * @param list<string> $matchOn match keys (relative to this prop) for pagination dedup
     */
    public static function merge(mixed $value, array $matchOn = []): MergeProp
    {
        return new MergeProp($value, false, $matchOn);
    }

    /**
     * Wrap a prop the client DEEP-merges into its current value (`deepMerge`).
     *
     * Like {@see self::merge()} but the client merges recursively, so nested
     * structures combine instead of the top-level value replacing wholesale.
     *
     * @param list<string> $matchOn match keys (relative to this prop) for pagination dedup
     */
    public static function deepMerge(mixed $value, array $matchOn = []): MergeProp
    {
        return new MergeProp($value, true, $matchOn);
    }

    /**
     * Override the build part of the Inertia version; the version stays
     * `{contract}.{build}` ({@see InertiaVersionManager::getVersion()}).
     */
    public static function version(string $version): void
    {
        InertiaVersionManager::setVersion($version);
    }

    /**
     * Hard redirect to a location outside the SPA.
     *
     * Returns `409 + X-Inertia-Location` for Inertia clients (triggers full browser load)
     * or a standard 302 for non-Inertia clients. Use only when the destination is a page
     * of this site that is not an Inertia page: a plain redirect to another site is already a
     * full page visit ({@see InertiaResponseListener}). For internal redirects after
     * POST/PUT/DELETE use `redirect()`.
     *
     * The request is the one given, else the one the kernel is dispatching
     * ({@see InertiaFactory::currentRequest()}); outside a dispatch the visit
     * counts as a plain browser visit. The PHP globals are never read.
     *
     * @param array<string, mixed> $params
     */
    public static function location(string $route, array $params = [], ?Request $request = null): RedirectResponse|Response
    {
        $url = self::resolveUrl($route, $params);
        $request ??= InertiaFactory::currentRequest();

        if ($request instanceof Request && $request->headers->get('X-Inertia')) {
            return new Response('', 409, [
                'X-Inertia-Location' => $url,
                'Vary' => 'X-Inertia',
            ]);
        }

        return new RedirectResponse($url);
    }

    /**
     * SPA-friendly redirect to another Inertia page (303 See Other).
     *
     * Per the Inertia protocol, POST/PUT/DELETE responses that redirect to another
     * Inertia page must use `303 See Other`. The client follows with GET and updates
     * the page in place — no full browser reload.
     *
     * @param array<string, mixed> $params
     */
    public static function redirect(string $route, array $params = []): RedirectResponse
    {
        return new RedirectResponse(
            self::resolveUrl($route, $params),
            Response::HTTP_SEE_OTHER,
        );
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function resolveUrl(string $route, array $params): string
    {
        if (!self::$urlResolver instanceof UrlResolverInterface) {
            throw new RuntimeException(
                'InertiaAdapter URL resolver not configured. Adapter must call '
                . self::class . '::useUrlResolver() (or ::useUrlGenerator(), ::setUrlGenerator()) during boot.'
            );
        }

        return self::$urlResolver->url($route, $params);
    }
}
