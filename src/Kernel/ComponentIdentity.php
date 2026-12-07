<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel;

use InvalidArgumentException;
use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Psr\Log\LoggerInterface;

/**
 * The identity of the component a container serves, for the defaults that
 * must not collide between two components (FW-015, Component state): the
 * default CSRF token id and the default cache pool.
 *
 * On a host it is the component name the adapter binds through
 * {@see HostComponentContextInterface}; in the standalone composition it is
 * the application id, from the `name` of the project's `composer.json`, held
 * in the container parameter {@see self::PARAMETER}. The id is lower-case and
 * holds only `[a-z0-9_]`: every other character becomes `_`
 * (`acme/shop-front` is `acme_shop_front`), which a cookie name, a cache
 * namespace and a directory name all accept.
 *
 * @internal
 */
final class ComponentIdentity
{
    /** The container parameter that holds the application id of the standalone composition. */
    public const string PARAMETER = 'middag.component_id';

    private static bool $fallbackWarned = false;

    private function __construct() {}

    /**
     * Warns once per process that a container knows no component identity
     * and falls back to a shared value.
     */
    public static function warnFallbackOnce(LoggerInterface $logger, string $fallback): void
    {
        if (self::$fallbackWarned) {
            return;
        }

        self::$fallbackWarned = true;
        $logger->warning(\sprintf('The container knows no component identity, so the defaults that carry it (the CSRF token id of a route without one, the namespace and directory of the default cache pool) use "%s", which every such component shares; the adapter binds a HostComponentContextInterface, or the standalone composition sets the application id.', $fallback));
    }

    /**
     * Clears the once-per-process warning flag, for tests.
     */
    public static function reset(): void
    {
        self::$fallbackWarned = false;
    }

    /**
     * The id of `$name`: lower-case, every character outside `[a-z0-9_]`
     * replaced by `_`.
     *
     * @throws InvalidArgumentException when nothing but separators is left
     */
    public static function normalize(string $name): string
    {
        $id = (string) preg_replace('/[^a-z0-9_]/', '_', strtolower($name));

        if ('' === trim($id, '_')) {
            throw new InvalidArgumentException(\sprintf('The component name "%s" leaves no letter or digit for an id.', $name));
        }

        return $id;
    }

    /**
     * The id of the component: the host's component name first, then the
     * application id of the composition, or null with neither.
     */
    public static function resolve(?HostComponentContextInterface $component, ?string $applicationId): ?string
    {
        if ($component instanceof HostComponentContextInterface) {
            return self::normalize($component->componentName());
        }

        return null === $applicationId || '' === $applicationId ? null : self::normalize($applicationId);
    }
}
