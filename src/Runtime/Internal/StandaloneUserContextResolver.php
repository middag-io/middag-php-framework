<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Runtime\Internal;

use Closure;
use Middag\Framework\Bus\Contract\UserContextResolverInterface;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Who is acting, for the bus of the standalone composition (FW-008, "Who
 * stamps the user context"; FW-025): the authenticator's user while a request
 * is handled, and null with no request (a CLI command, a worker, the
 * scheduler) without building the authenticator, whose session the CLI SAPI
 * refuses.
 *
 * @internal
 */
final readonly class StandaloneUserContextResolver implements UserContextResolverInterface
{
    /**
     * @param Closure(): AuthenticatorInterface $authenticator
     */
    public function __construct(
        private ?RequestStack $requestStack,
        private Closure $authenticator,
    ) {}

    public function getCurrentUserId(): int|string|null
    {
        if (!$this->requestStack?->getMainRequest() instanceof Request) {
            return null;
        }

        return ($this->authenticator)()->id();
    }
}
