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
use Middag\Framework\Http\Security\CsrfTokenShareListener;
use Middag\Framework\Http\Session\FlashShareListener;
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
 * every field of its {@see InertiaConfiguration}. It then calls every
 * {@see SharedPropsProviderInterface} of its own container, in the order of
 * the tag's priority, and shares what they return; two providers that return
 * the same key throw a `LogicException` naming both. It records that request
 * in an instance field, compared by identity, never in a request attribute.
 *
 * The providers may read the database, so the standalone composition, which has
 * a limit of requests, splits the two steps: {@see self::onSettings()} at 384
 * and {@see self::onSharedProps()} at 251, right after the limit (252). A
 * refused request then runs no provider, and an error page built with Inertia
 * still has the settings. Every other composition does both in
 * {@see self::onRequest()}.
 *
 * On `kernel.view` (priority 8) it turns an {@see InertiaResponse} returned by
 * the controller into the HTTP response, but only for the request it recorded.
 * Any other request (a sub-request, a request of another plugin, a kernel
 * without a configuration) throws a `LogicException` naming the route, before
 * the shared props are read.
 *
 * Without a configuration it writes nothing and calls no provider, so a
 * composition that renders no Inertia page never touches the static state.
 *
 * @api
 */
final class InertiaRequestListener
{
    /**
     * Shared props the framework's own listeners write; a provider may not
     * return them, or the listener would overwrite it without a word.
     *
     * @var array<string, class-string>
     */
    private const array RESERVED_PROPS = [
        'flash' => FlashShareListener::class,
        'errors' => FlashShareListener::class,
        CsrfTokenShareListener::PROP => CsrfTokenShareListener::class,
    ];

    private ?Request $recorded = null;

    /**
     * @internal only the kernel builds it
     *
     * @param iterable<mixed>       $sharedProps the providers of this container, keyed by service id
     *                                           (the kernel passes the tagged iterator of
     *                                           {@see SharedPropsProviderInterface::TAG})
     * @param null|Closure(): mixed $afterWrite  called once the state is written; the
     *                                           kernel passes the closure of its
     *                                           {@see InertiaSharedPropsResetter},
     *                                           so the reset service exists when the
     *                                           request ends (Symfony resets only the
     *                                           services already built)
     */
    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly ?InertiaConfiguration $configuration = null,
        private readonly ?Closure $afterWrite = null,
        private readonly iterable $sharedProps = [],
    ) {}

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 384)]
    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || !$this->configuration instanceof InertiaConfiguration) {
            return;
        }

        $request = $event->getRequest();
        $this->write($this->configuration, $request);
        $this->share($request);
        $this->record($request);
    }

    /**
     * The first step alone: the settings, with no provider called.
     *
     * @internal the listener of the standalone composition
     */
    public function onSettings(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || !$this->configuration instanceof InertiaConfiguration) {
            return;
        }

        $this->write($this->configuration, $event->getRequest());
        $this->record($event->getRequest());
    }

    /**
     * The second step alone: the props of the providers.
     *
     * @internal the listener of the standalone composition
     */
    public function onSharedProps(RequestEvent $event): void
    {
        if ($this->isRecorded($event->getRequest())) {
            $this->share($event->getRequest());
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
                'The route "%s" returned an Inertia response for a request this kernel did not serve as its main request (a sub-request, a request of another plugin, or a kernel without an Inertia configuration).',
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

    private function write(InertiaConfiguration $configuration, Request $request): void
    {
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
    }

    private function share(Request $request): void
    {
        foreach ($this->collectSharedProps($request) as $key => $value) {
            InertiaManager::share($key, $value);
        }
    }

    private function record(Request $request): void
    {
        $this->recorded = $request;

        if ($this->afterWrite instanceof Closure) {
            ($this->afterWrite)();
        }
    }

    /**
     * The props of every provider, in the iterator's order.
     *
     * @return array<string, mixed>
     *
     * @throws LogicException when a provider is not a {@see SharedPropsProviderInterface},
     *                        returns a key that is not a non-empty string, or returns a
     *                        key another provider already returned
     */
    private function collectSharedProps(Request $request): array
    {
        $props = [];
        $owners = [];

        foreach ($this->sharedProps as $id => $provider) {
            $name = is_string($id) ? $id : get_debug_type($provider);

            if (!$provider instanceof SharedPropsProviderInterface) {
                throw new LogicException(sprintf('The Inertia shared props provider "%s" does not implement %s.', $name, SharedPropsProviderInterface::class));
            }

            // The return type is a promise of the implementation; the key is checked.
            /** @var array<array-key, mixed> $provided */
            $provided = $provider->provide($request);

            foreach ($provided as $key => $value) {
                if (!is_string($key) || '' === $key) {
                    throw new LogicException(sprintf('The Inertia shared props provider "%s" returned a prop without a non-empty string key.', $name));
                }

                if (array_key_exists($key, self::RESERVED_PROPS)) {
                    throw new LogicException(sprintf('The Inertia shared props provider "%s" returned the reserved prop "%s", which %s writes; choose another key.', $name, $key, self::RESERVED_PROPS[$key]));
                }

                if (array_key_exists($key, $owners)) {
                    throw new LogicException(sprintf('The Inertia shared prop "%s" is returned by two providers, "%s" and "%s"; a shared prop has one provider.', $key, $owners[$key], $name));
                }

                $owners[$key] = $name;
                $props[$key] = $value;
            }
        }

        return $props;
    }
}
