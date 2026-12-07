<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Runtime;

use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * The session cookie of the standalone composition (FW-025, Cookies). There is
 * no `httpOnly` field: the session cookie is always `HttpOnly`. The
 * `XSRF-TOKEN` cookie takes `path`, `domain`, `secure` and `sameSite`
 * from the same object.
 *
 * @api
 */
final readonly class SessionCookieOptions
{
    /**
     * @param null|string $name   null: `<application id>_session`, the application id coming from the `name` of the project's `composer.json` (FW-015, Component state)
     * @param null|bool   $secure null: `Secure` when the request is secure (trusted proxies honoured)
     *
     * @throws InvalidArgumentException for an empty name, a negative lifetime, an unknown SameSite value, or `none` without `secure: true`
     */
    public function __construct(
        public ?string $name = null,
        public int $lifetime = 0,
        public string $path = '/',
        public ?string $domain = null,
        public ?bool $secure = null,
        public string $sameSite = Cookie::SAMESITE_LAX,
    ) {
        if (null !== $name && 1 !== preg_match('/^[A-Za-z0-9_-]+$/', $name)) {
            throw new InvalidArgumentException(sprintf('The session cookie name "%s" must be non-empty and hold only letters, digits, "_" and "-".', $name));
        }

        if ($lifetime < 0) {
            throw new InvalidArgumentException('The session cookie lifetime cannot be negative.');
        }

        if (!\in_array($sameSite, [Cookie::SAMESITE_LAX, Cookie::SAMESITE_STRICT, Cookie::SAMESITE_NONE], true)) {
            throw new InvalidArgumentException(sprintf('The session cookie SameSite value "%s" is not one of lax, strict, none.', $sameSite));
        }

        if (Cookie::SAMESITE_NONE === $sameSite && true !== $secure) {
            throw new InvalidArgumentException('A session cookie with SameSite=None needs secure: true.');
        }
    }

    /**
     * The scalar form the container stores as a parameter.
     *
     * @return array{name: null|string, lifetime: int, path: string, domain: null|string, secure: null|bool, same_site: string}
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'lifetime' => $this->lifetime,
            'path' => $this->path,
            'domain' => $this->domain,
            'secure' => $this->secure,
            'same_site' => $this->sameSite,
        ];
    }
}
