<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Inertia;

use Closure;
use LogicException;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ViewEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The single writer of the process-wide Inertia state.
 *
 * On `kernel.request` (priority 384, above every listener that can answer
 * before the router), on the main request only, it resets
 * {@see InertiaAdapter}, {@see InertiaFactory} and {@see InertiaVersionManager},
 * flushes {@see InertiaManager}, binds the kernel's request stack and writes
 * every field of its {@see InertiaConfiguration}. It records that request in an
 * instance field, compared by identity, never in a request attribute.
 *
 * On `kernel.view` (priority 8) it turns an {@see InertiaResponse} returned by
 * the controller into the HTTP response, but only for the request it recorded.
 * Any other request (a sub-request, a request of another product, a kernel
 * without a configuration) throws a `LogicException` naming the route, before
 * the shared props are read.
 *
 * Without a configuration it writes nothing, so a composition that renders no
 * Inertia page never touches the static state.
 *
 * @api
 */
final class InertiaRequestListener
{
    private ?Request $recorded = null;

    /**
     * @param null|Closure(): mixed $afterWrite called once the state is written; the
     *                                          kernel passes the closure of its
     *                                          {@see InertiaSharedPropsResetter},
     *                                          so the reset service exists when the
     *                                          request ends (Symfony resets only the
     *                                          services already built)
     */
    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly ?InertiaConfiguration $configuration = null,
        private readonly ?Closure $afterWrite = null,
    ) {}

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 384)]
    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || !$this->configuration instanceof InertiaConfiguration) {
            return;
        }

        $configuration = $this->configuration;

        InertiaAdapter::reset();
        InertiaFactory::reset();
        InertiaVersionManager::reset();
        InertiaManager::flush();

        InertiaFactory::bindRequestStack($this->requestStack);
        InertiaFactory::setAppId($configuration->appId);

        if (null !== $configuration->version) {
            InertiaVersionManager::setVersion($configuration->version);
        }

        if (null !== $configuration->bundlePath) {
            InertiaVersionManager::setBundlePath($configuration->bundlePath);
        }

        $request = $event->getRequest();

        // Each closure of the configuration receives the request it serves as
        // its last argument, as a controller argument receives it in Symfony.
        if ($configuration->urlGenerator instanceof Closure) {
            $urlGenerator = $configuration->urlGenerator;
            InertiaAdapter::setUrlGenerator(static fn (string $route, array $parameters): string => $urlGenerator($route, $parameters, $request));
        }

        if ($configuration->htmlBootstrap instanceof Closure) {
            $htmlBootstrap = $configuration->htmlBootstrap;
            InertiaFactory::setHtmlBootstrap(static fn (array $page, string $json, string $attribute): Response => $htmlBootstrap($page, $json, $attribute, $request));
        }

        foreach ($configuration->sharedProps as $key => $value) {
            InertiaManager::share($key, static fn (): mixed => $value($request));
        }

        $this->recorded = $request;

        if ($this->afterWrite instanceof Closure) {
            ($this->afterWrite)();
        }
    }

    #[AsEventListener(event: KernelEvents::VIEW, priority: 8)]
    public function onView(ViewEvent $event): void
    {
        $result = $event->getControllerResult();

        if (!$result instanceof InertiaResponse) {
            return;
        }

        $request = $event->getRequest();

        if (!$this->isRecorded($request)) {
            $route = $request->attributes->get('_route');

            throw new LogicException(sprintf(
                'The route "%s" returned an Inertia response for a request this kernel did not serve as its main request (a sub-request, a request of another product, or a kernel without an Inertia configuration).',
                is_string($route) ? $route : $request->getPathInfo(),
            ));
        }

        $event->setResponse($result->toResponse());
    }

    /**
     * Whether `$request` is the main request this listener wrote for.
     */
    public function isRecorded(Request $request): bool
    {
        return $this->recorded instanceof Request && $this->recorded === $request;
    }

    /**
     * Whether this listener wrote the Inertia state for a request that has
     * not been reset yet.
     */
    public function hasRecorded(): bool
    {
        return $this->recorded instanceof Request;
    }

    /**
     * Forgets the recorded request; called by {@see InertiaSharedPropsResetter}.
     */
    public function forget(): void
    {
        $this->recorded = null;
    }
}
