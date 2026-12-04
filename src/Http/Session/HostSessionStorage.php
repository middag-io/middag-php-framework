<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Session;

use Symfony\Component\HttpFoundation\Session\Storage\SessionStorageInterface;

/**
 * The contract of a session storage whose session, or whose store, belongs to
 * the host.
 *
 * It holds no PHP-session code, so a host picks the base that fits its store:
 * a Moodle adapter extends `PhpBridgeSessionStorage`, a WordPress adapter writes
 * a storage over user meta or a transient. What the framework asks of every
 * implementation:
 *
 * - `start()` and `getBag()` throw {@see HostSessionInactiveException} when
 *   {@see self::hostSessionActive()} is false;
 * - with {@see self::supportsRegenerate()} false, `regenerate()` throws
 *   {@see HostSessionOwnedException}; with it true, it changes the id and keeps
 *   the data;
 * - with {@see self::supportsSave()} false, `save()` does nothing and the host
 *   closes the session; with it true, `save()` persists the bags to the host
 *   store.
 *
 * `middag/framework` ships a conformance kit for it:
 * {@see Conformance\HostSessionStorageConformanceTestCase}.
 *
 * @api
 */
interface HostSessionStorage extends SessionStorageInterface
{
    /**
     * Whether the host's own session is open right now.
     */
    public function hostSessionActive(): bool;

    /**
     * Whether the framework may change the session id.
     */
    public function supportsRegenerate(): bool;

    /**
     * Whether `save()` persists the bags to the host store.
     */
    public function supportsSave(): bool;
}
