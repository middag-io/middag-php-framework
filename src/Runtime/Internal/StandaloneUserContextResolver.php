<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Runtime\Internal;

use Closure;
use Middag\Framework\Bus\Context\Impersonation;
use Middag\Framework\Bus\Contract\UserContextResolverInterface;
use Middag\Framework\Bus\Middleware\UserContextFrame;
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
 * While the bus handles a message, the user of that message's stamp wins over
 * the request's: a handler that a sync:// transport runs inside a request sees
 * the user the message was sent for, null for system work, as on Moodle and
 * WordPress, where the stamp is applied on receipt.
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
        private ?UserContextFrame $frame = null,
    ) {}

    public function getCurrentUserId(): int|string|null
    {
        if ($this->frame instanceof UserContextFrame && $this->frame->isOpen()) {
            return $this->frame->current()->getUserId();
        }

        if (!$this->requestStack?->getMainRequest() instanceof Request) {
            return null;
        }

        return ($this->authenticator)()->id();
    }

    /**
     * Who acted when the message in hand was sent. The composition has no entry
     * as another person: an application that has one binds its own resolver.
     */
    public function getImpersonation(): ?Impersonation
    {
        return $this->frame instanceof UserContextFrame && $this->frame->isOpen() ? $this->frame->current()->getImpersonation() : null;
    }
}
