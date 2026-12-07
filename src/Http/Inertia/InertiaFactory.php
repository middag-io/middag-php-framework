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
use Middag\Ui\Envelope\Contract\ContractEnvelopeInterface;
use Middag\Ui\Page\Contract\PageContractInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;

/**
 * Factory responsible for creating Inertia responses.
 *
 * Platform-agnostic: also exposes the optional host HTML bootstrap
 * registration point used by {@see InertiaResponse::toResponse()} for the
 * first-visit branch. The Moodle/WP adapter registers its bootstrap closure
 * during boot; the closure receives the response payload plus its safely
 * encoded JSON forms (`array $page, string $json, string $attr`) and returns
 * a {@see Response}.
 *
 * Static by design (configuration seam, invariant protocol) — see the rationale
 * on {@see InertiaAdapter}.
 *
 * Host-facing: the boot-time registration point plus {@see self::page()} (the
 * contract→Inertia response bridge consumed by controllers) form the supported
 * integration surface.
 *
 * @api
 */
final class InertiaFactory
{
    /** @var null|Closure(array, string, string): Response */
    private static ?Closure $htmlBootstrap = null;

    /**
     * DOM id of the SPA mount element and the Inertia page-data <script>.
     *
     * Shared JS↔PHP contract: must equal the consumer's `createInertiaApp({ id })`.
     * Defaults to Inertia's conventional `"app"`; a component composition root
     * overrides it (e.g. `setAppId('middag-app')`) so the generic framework/host
     * adapters stay component-agnostic and each component owns its own mount id.
     */
    private static string $appId = 'app';

    /**
     * The request stack of the kernel that dispatches, bound when the kernel's
     * `request_stack` service is built. It is the only source of "the current
     * request" for the static entry points: the PHP globals are never read.
     */
    private static ?RequestStack $requestStack = null;

    /**
     * Whether `$requestStack` is the stack bound now, so a container unbinds
     * only its own stack and never the one another plugin bound.
     *
     * @internal
     */
    public static function isBound(RequestStack $requestStack): bool
    {
        return self::$requestStack === $requestStack;
    }

    /**
     * Restore the defaults: no HTML bootstrap, the mount id `"app"` and no
     * bound request stack.
     */
    public static function reset(): void
    {
        self::$htmlBootstrap = null;
        self::$appId = 'app';
        self::$requestStack = null;
    }

    /**
     * Binds (or, with null, unbinds) the request stack the static entry points
     * read the dispatched request from. The composition calls it once, as the
     * configurator of the `request_stack` service.
     */
    public static function bindRequestStack(?RequestStack $requestStack): void
    {
        self::$requestStack = $requestStack;
    }

    /**
     * The request being dispatched, or null outside a dispatch (no kernel bound
     * or an empty stack). There is no fallback to the PHP globals.
     */
    public static function currentRequest(): ?Request
    {
        return self::$requestStack?->getCurrentRequest();
    }

    /**
     * Build an Inertia response wrapper for the given component and props.
     *
     * @param array<string, mixed> $props
     */
    public static function render(string $component, array $props = [], ?Request $request = null): InertiaResponse
    {
        return new InertiaResponse($component, $props, $request);
    }

    /**
     * Build an Inertia response from a middag-io/ui contract envelope.
     *
     * THE bridge the framework exists for: a server-built PageContract / Fragment
     * becomes an Inertia response with the envelope folded into a reserved
     * `contract` prop. Full visit → HTML shell, X-Inertia → JSON, partial reloads
     * and entity normalization are all inherited from {@see InertiaResponse} (the
     * envelope is JsonSerializable, so it serializes via jsonSerialize(), which
     * already carries the contract `version` for the client to route on).
     *
     * The component name is derived from the envelope so the JS renderer can pick
     * its full-page vs fragment renderer: a PageContract resolves to `Page`, any
     * other envelope (Fragment) to `Fragment`. Page-local props merge alongside
     * the reserved `contract` prop.
     *
     * @param array<string, mixed> $extraProps merged alongside the contract
     */
    public static function page(
        ContractEnvelopeInterface $contract,
        array $extraProps = [],
        ?Request $request = null,
    ): InertiaResponse {
        $component = $contract instanceof PageContractInterface ? 'Page' : 'Fragment';

        return new InertiaResponse($component, ['contract' => $contract] + $extraProps, $request);
    }

    /**
     * Register the host-specific HTML bootstrap closure.
     *
     * @param Closure(array, string, string): Response $bootstrap
     */
    public static function setHtmlBootstrap(Closure $bootstrap): void
    {
        self::$htmlBootstrap = $bootstrap;
    }

    /**
     * Returns the registered HTML bootstrap closure, or null if none configured.
     *
     * @return null|Closure(array, string, string): Response
     */
    public static function getHtmlBootstrap(): ?Closure
    {
        return self::$htmlBootstrap;
    }

    /**
     * Set the SPA mount id (must match the consumer's createInertiaApp id).
     *
     * Called by the component composition root during bootstrap, alongside the
     * other host configuration seams.
     *
     * The id is written into the HTML bootstrap (the mount element's `id` and
     * the page script's `data-page`), so it must look like a DOM id token:
     * `^[A-Za-z][\w-]*$`. Anything else is refused.
     *
     * @throws InvalidArgumentException when the id is not a letter followed by letters, digits, `_` or `-`
     */
    public static function setAppId(string $appId): void
    {
        if (1 !== preg_match('/^[A-Za-z][\w-]*$/D', $appId)) {
            throw new InvalidArgumentException(sprintf(
                'The Inertia app id must start with a letter and contain only letters, digits, "_" or "-"; got "%s".',
                addcslashes(mb_strimwidth($appId, 0, 40, '...'), "\0..\37\177"),
            ));
        }

        self::$appId = $appId;
    }

    /**
     * The configured SPA mount id, or the Inertia default `"app"` if unset.
     */
    public static function getAppId(): string
    {
        return self::$appId;
    }
}
