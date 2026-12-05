<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\HostKernel;

use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\EventListener\RouteAccessListener;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Security\AccessRequirementReader;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * A kernel a host composes on its own: it counts the requests it handles, and
 * with `$withGate` false it leaves the access listener out, as a wrong host
 * would.
 *
 * @internal
 */
final class CountingHostKernel implements HttpKernelInterface
{
    public int $handled = 0;

    private readonly HttpKernel $inner;

    /**
     * @param callable(ControllerEvent): void $middleware
     */
    public function __construct(AccessGate $gate, AuthenticatorInterface $authenticator, callable $middleware, ValueResolverInterface $resolver, bool $withGate = true)
    {
        $dispatcher = new EventDispatcher();

        if ($withGate) {
            $dispatcher->addListener(KernelEvents::CONTROLLER, new RouteAccessListener($gate, new AccessRequirementReader(), $authenticator), 128);
        }

        $dispatcher->addListener(KernelEvents::CONTROLLER, $middleware, 64);
        $this->inner = new HttpKernel($dispatcher, new ControllerResolver(), null, new ArgumentResolver(null, [$resolver]));
    }

    public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
    {
        ++$this->handled;

        return $this->inner->handle($request, $type, $catch);
    }
}
