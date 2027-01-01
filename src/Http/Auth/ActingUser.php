<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Auth;

use Closure;
use LogicException;
use Middag\Framework\Bus\Context\Impersonation;
use Middag\Framework\Bus\Context\UserContextStamp;
use Middag\Framework\Bus\Contract\UserContextResolverInterface;
use Middag\Framework\Bus\Middleware\UserContextFrame;
use Middag\Framework\Bus\Worker\FailedWork;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Security\AccessRequirementReader;
use Middag\Framework\Http\Security\AccessSource;
use Middag\Framework\Logging\LogTrace;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Throwable;
use WeakMap;

/**
 * Who acts, asked by the log ({@see LogTrace}) and with no effect: the question
 * never opens a session, and never ends one.
 *
 * While the bus handles a message, and while its failure is told, it is the
 * context of that message. Otherwise
 * it is what the bound {@see UserContextResolverInterface} answers:
 *
 * - where the host owns the session, at each question;
 * - elsewhere, only when the answer needs nothing new. The session is open and
 *   holds a valid login, or the access gate has just accepted the person. What was
 *   learned stays until the request ends, so the lines after the session is
 *   closed say it too. Before that, and in a command, nobody is said.
 *
 * @internal
 */
final class ActingUser implements UserContextResolverInterface
{
    /** The parameter that says the host owns the session. */
    public const string HOST_SESSION_PARAMETER = 'middag.session.host';

    /** @var WeakMap<Request, true> the requests whose person the gate accepted */
    private readonly WeakMap $accepted;

    /** @var WeakMap<Request, UserContextStamp> what each request said last */
    private readonly WeakMap $known;

    /** The request that was answered and whose work after the answer runs now: it left the stack. */
    private ?Request $ending = null;

    /**
     * @param Closure(): UserContextResolverInterface $resolver
     * @param null|Closure(): ?AuthenticatorInterface $authenticator
     */
    public function __construct(
        private readonly Closure $resolver,
        private readonly bool $hostSession = true,
        private readonly ?RequestStack $requestStack = null,
        private readonly ?UserContextFrame $frame = null,
        private readonly ?Closure $authenticator = null,
        private readonly ?AccessRequirementReader $reader = null,
        private readonly ?FailedWork $failed = null,
    ) {
        $this->accepted = new WeakMap();
        $this->known = new WeakMap();
    }

    public function getCurrentUserId(): int|string|null
    {
        $work = $this->inWork();

        if ($work instanceof UserContextStamp) {
            return $work->getUserId();
        }

        return $this->hostSession ? ($this->resolver)()->getCurrentUserId() : $this->inRequest()?->getUserId();
    }

    public function getImpersonation(): ?Impersonation
    {
        $work = $this->inWork();

        if ($work instanceof UserContextStamp) {
            return $work->getImpersonation();
        }

        return $this->hostSession ? ($this->resolver)()->getImpersonation() : $this->inRequest()?->getImpersonation();
    }

    /**
     * Right after the access gate (128), which stops the event when it refuses.
     * When the route asks for a login, there is a person, and the gate has already
     * asked who.
     */
    #[AsEventListener(event: KernelEvents::CONTROLLER, priority: 127)]
    public function accept(ControllerEvent $event): void
    {
        $request = $this->requestStack?->getMainRequest();

        if ($this->hostSession || !$request instanceof Request || !$this->requiresLogin($event->getController())) {
            return;
        }

        $this->accepted[$request] = true;

        try {
            // Learned now: the session may be closed when the next line is written.
            if ($this->isOpen($request)) {
                $this->inRequest();
            }
        } catch (Throwable) {
            // Only the log would use the answer.
        }
    }

    #[AsEventListener(event: KernelEvents::TERMINATE, priority: 2048)]
    public function beginEnd(TerminateEvent $event): void
    {
        $this->ending = $event->getRequest();
    }

    #[AsEventListener(event: KernelEvents::TERMINATE, priority: -2048)]
    public function end(): void
    {
        $this->ending = null;
    }

    /**
     * The context of the message that is handled now, or whose failure is told now.
     */
    private function inWork(): ?UserContextStamp
    {
        return $this->frame?->isOpen() === true ? $this->frame->current() : $this->failed?->user();
    }

    private function inRequest(): ?UserContextStamp
    {
        $request = $this->requestStack?->getMainRequest();

        if (!$request instanceof Request) {
            return $this->ending instanceof Request ? $this->known[$this->ending] ?? null : null;
        }

        if ($this->isOpen($request)) {
            if (!$this->holdsALogin($request)) {
                unset($this->known[$request], $this->accepted[$request]);

                return null;
            }
        } elseif (isset($this->known[$request]) || !isset($this->accepted[$request])) {
            return $this->known[$request] ?? null;
        }

        $resolver = ($this->resolver)();
        $userId = $resolver->getCurrentUserId();

        return $this->known[$request] = new UserContextStamp($userId, null === $userId ? null : $resolver->getImpersonation());
    }

    private function isOpen(Request $request): bool
    {
        return $request->hasSession(true) && $request->getSession()->isStarted();
    }

    /**
     * Whether asking who is in the open session changes nothing. An authenticator
     * ends a session that is over when it is asked, so only its own reader, or the
     * gate, says that this one is not.
     */
    private function holdsALogin(Request $request): bool
    {
        $authenticator = $this->authenticator instanceof Closure ? ($this->authenticator)() : null;

        return match (true) {
            $authenticator instanceof SessionAuthenticator => $authenticator->holdsAValidLogin(),
            $authenticator instanceof AuthenticatorInterface => isset($this->accepted[$request]),
            default => true,
        };
    }

    private function requiresLogin(mixed $controller): bool
    {
        if (!$this->authenticator instanceof Closure || !($this->authenticator)() instanceof AuthenticatorInterface) {
            return false;
        }

        try {
            return AccessSource::OptOut !== $this->reader?->forCallable($controller)->source;
        } catch (LogicException) {
            return false;
        }
    }
}
