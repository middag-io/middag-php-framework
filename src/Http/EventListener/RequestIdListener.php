<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\EventListener;

use Middag\Framework\Observability\RequestId;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Exception\ConflictingHeadersException;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use WeakMap;

/**
 * Gives each main request an id of ours ({@see RequestId}), and puts it in the
 * answer as `X-Request-Id`, the answer of an error included.
 *
 * The id that arrives in the same header is ignored. It is kept beside ours only
 * when it is valid and comes from one of the `$trustedCallers`: the address of
 * who connects, or the one of the client behind a trusted proxy.
 *
 * The answer gets the header first, so a listener of the application that writes
 * another one still wins, and again at the end, only when a step in between
 * replaced the whole answer.
 *
 * @internal
 */
final readonly class RequestIdListener
{
    /** @var WeakMap<Request, array{null|string, null|string}> what was there before each request being served */
    private WeakMap $before;

    /**
     * @param list<string> $trustedCallers IP addresses or CIDR ranges of the systems whose id is kept
     */
    public function __construct(
        private RequestId $requestId,
        private array $trustedCallers = [],
    ) {
        $this->before = new WeakMap();
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 1024)]
    public function begin(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $this->before[$request] = [$this->requestId->current(), $this->requestId->external()];
        $this->requestId->set(RequestId::generate(), $this->sentByATrustedCaller($request));
    }

    #[AsEventListener(event: KernelEvents::RESPONSE, priority: 1024)]
    public function answer(ResponseEvent $event): void
    {
        if ($event->isMainRequest() && $this->requestId->current() !== null) {
            $event->getResponse()->headers->set(RequestId::HEADER, $this->requestId->current());
        }
    }

    #[AsEventListener(event: KernelEvents::RESPONSE, priority: -256)]
    public function answerAgain(ResponseEvent $event): void
    {
        if (!$event->getResponse()->headers->has(RequestId::HEADER)) {
            $this->answer($event);
        }
    }

    /**
     * Last, so what the other listeners do after the answer still has the id.
     */
    #[AsEventListener(event: KernelEvents::TERMINATE, priority: -2048)]
    public function end(TerminateEvent $event): void
    {
        $request = $event->getRequest();

        if (isset($this->before[$request])) {
            $this->requestId->set(...$this->before[$request]);
            unset($this->before[$request]);
        }
    }

    private function sentByATrustedCaller(Request $request): ?string
    {
        $sent = $request->headers->get(RequestId::HEADER);

        if ($this->trustedCallers === [] || !RequestId::isValid($sent)) {
            return null;
        }

        try {
            $addresses = [$request->server->get('REMOTE_ADDR'), $request->getClientIp()];
        } catch (ConflictingHeadersException) {
            return null;
        }

        foreach ($addresses as $address) {
            if (is_string($address) && IpUtils::checkIp($address, $this->trustedCallers)) {
                return $sent;
            }
        }

        return null;
    }
}
