<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Security;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Csrf\CsrfTokenManager;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Csrf\TokenGenerator\UriSafeTokenGenerator;
use Symfony\Component\Security\Csrf\TokenStorage\TokenStorageInterface;

/**
 * Builds the Symfony token manager for one request (FW-021).
 *
 * The manager is never built with the constructor defaults: the default
 * storage opens a session with the PHP defaults and the default namespace reads
 * `$_SERVER['HTTPS']`. Every argument is passed. The generator is a 256-bit
 * `UriSafeTokenGenerator`, the storage is the one injected (over the hardened
 * session), and the namespace is a callable over `$request->isSecure()`, so a
 * token made on HTTP is not valid on HTTPS. `isSecure()` reads
 * `X-Forwarded-Proto` only through `Request::setTrustedProxies()`, which the
 * composition calls before it creates the request.
 *
 * It is a factory, not a shared manager, because the namespace callable takes
 * the request explicitly and must not depend on a request pushed on a stack.
 *
 * @api
 */
final readonly class CsrfTokenVerifierFactory
{
    private const int TOKEN_BITS = 256;

    public function __construct(
        private TokenStorageInterface $storage,
    ) {}

    public function manager(Request $request): CsrfTokenManagerInterface
    {
        return new CsrfTokenManager(
            new UriSafeTokenGenerator(self::TOKEN_BITS),
            $this->storage,
            static fn (): string => $request->isSecure() ? 'https-' : '',
        );
    }
}
