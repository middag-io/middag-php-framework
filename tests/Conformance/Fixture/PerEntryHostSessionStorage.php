<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Fixture;

use Middag\Framework\Http\Session\HostSessionStorage;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The session storage of a host that keeps the session per entry, as Moodle
 * does: the entry is fixed for the process (`NO_MOODLE_COOKIES`, the
 * web-service entry), and the stateless entry never reads the session cookie,
 * so on it the host session is closed whatever the browser sends. The
 * browser entry reads the cookie.
 *
 * @internal
 */
final class PerEntryHostSessionStorage extends MockArraySessionStorage implements HostSessionStorage
{
    public function __construct(
        private readonly bool $statelessEntry,
        private readonly string $cookieName,
    ) {
        parent::__construct();
    }

    public function hostSessionActive(): bool
    {
        if ($this->statelessEntry) {
            return false;
        }

        return isset($_COOKIE[$this->cookieName]) && '' !== $_COOKIE[$this->cookieName];
    }

    public function supportsRegenerate(): bool
    {
        return false;
    }

    public function supportsSave(): bool
    {
        return false;
    }
}
