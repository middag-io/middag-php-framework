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

use Symfony\Component\HttpFoundation\Request;

/**
 * A source of Inertia shared props, as a service of one product's container.
 *
 * A service that implements this interface is autoconfigured with the tag
 * {@see self::TAG}. {@see InertiaRequestListener} receives every tagged
 * service of its own container as a tagged iterator, ordered by the tag's
 * `priority` attribute (highest first, as Symfony's tagged iterators), and
 * calls {@see self::provide()} once, on the main request it serves, before it
 * shares the result. A provider is a private service: nothing else reads it,
 * and a provider of another container is never called.
 *
 * Each value is shared under its key. A value that costs anything is a
 * `Closure`: it stays raw until the page is built, runs once, and is skipped
 * by a partial reload that does not ask for its key. A static value is
 * returned as is.
 *
 * Two providers of one container that return the same key make the listener
 * throw a `LogicException` naming both services: a key has one owner.
 *
 * @api
 */
interface SharedPropsProviderInterface
{
    /** The tag of every shared props provider. */
    public const string TAG = 'middag.inertia.shared_props';

    /**
     * The shared props for `$request`, the main request the listener serves.
     *
     * @return array<string, mixed> prop name => value or `Closure(): mixed`
     */
    public function provide(Request $request): array;
}
