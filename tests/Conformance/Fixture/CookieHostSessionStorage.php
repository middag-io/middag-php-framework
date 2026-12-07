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
 * A host session storage that, as a host does, decides from the session
 * cookie the browser sent: the host session is open while `$_COOKIE` holds
 * the host's session cookie and its user id.
 *
 * @internal
 */
final class CookieHostSessionStorage extends MockArraySessionStorage implements HostSessionStorage
{
    public function __construct(private readonly string $cookieName)
    {
        parent::__construct();
    }

    public function hostSessionActive(): bool
    {
        return isset($_COOKIE[$this->cookieName]) && '' !== $_COOKIE[$this->cookieName];
    }

    /**
     * The user the host session belongs to, read from the cookie.
     */
    public function userId(): ?string
    {
        return $this->hostSessionActive() ? (string) $_COOKIE[$this->cookieName] : null;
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
