<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Controller;

use LogicException;
use Middag\Framework\Http\Contract\ControllerInterface;
use Middag\Framework\Http\Inertia\InertiaAdapter;
use Middag\Framework\Http\Middleware\ShareFlashMiddleware;
use Middag\Framework\Http\Session\FlashBag;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Throwable;

/**
 * Abstract base controller — platform-agnostic parent for all HTTP controllers.
 *
 * Provides PSR-11 container injection, Symfony request handling, and basic
 * response helpers. Platform adapters (Moodle, WP) extend this class to add
 * platform-specific page setup, auth, and rendering logic.
 *
 * The helpers that carry a Symfony `AbstractController` name follow its
 * signature and behaviour: {@see self::redirect()},
 * {@see self::redirectToRoute()}, {@see self::generateUrl()} and
 * {@see self::createNotFoundException()}. The others keep their own names
 * ({@see self::jsonResponse()}, {@see self::flash()}); `render()` is left to
 * each host adapter, whose page rendering differs.
 *
 * @api
 *
 * @see ControllerInterface
 */
abstract class AbstractController implements ControllerInterface
{
    protected ContainerInterface $container;

    protected ?Request $request = null;

    /**
     * The query parameters of the bound request; set by {@see self::initializeRequest()}.
     *
     * @var array<string, mixed>
     */
    protected array $params = [];

    /**
     * The decoded body of the bound request; set by {@see self::initializeRequest()}.
     *
     * @var array<string, mixed>
     */
    protected array $payload = [];

    /**
     * Whether a subclass has already produced the response for this request.
     *
     * A host-adapter extension point: a subclass flips this once it has emitted
     * output so re-entrant dispatch can short-circuit. The OSS base never reads
     * it; it exists purely as a stable seam for host controller bases.
     */
    protected bool $handled = false;

    /**
     * Inject the service container.
     *
     * Called automatically by the HttpKernel during resolution. It only stores
     * the container: the request state comes from {@see self::setRequest()}.
     */
    public function setContainer(ContainerInterface $container): void
    {
        $this->container = $container;
    }

    /**
     * Inject the current HTTP request, then run {@see self::initializeRequest()}.
     *
     * The kernel calls it with the request it dispatches; the controller never
     * builds a request from the PHP globals.
     */
    public function setRequest(Request $request): void
    {
        $this->request = $request;
        $this->initializeRequest();
    }

    /**
     * Host extension point: the adapter's entry point for its page flow.
     *
     * Empty by default. The kernel invokes the route-matched action, not this
     * method; a host adapter overrides it to apply its login, context and page
     * setup, and calls it from its own flow (from {@see self::preHandle()} or
     * before rendering).
     */
    public function handle(): void {}

    /**
     * Host extension point: runs before every route-matched action.
     *
     * The kernel calls it after the route's auth flags are applied and before
     * the action's arguments are resolved. Empty by default; a host adapter
     * overrides it to run its own checks (login, capabilities, CSRF) or to call
     * {@see self::handle()}.
     */
    public function preHandle(): void {}

    /**
     * Mark the controller as requiring an authenticated session.
     *
     * Platform adapters override to apply platform-specific login checks.
     */
    public function setRequireLogin(): void {}

    /**
     * Declare capabilities the current user must hold.
     *
     * @param array<int, string> $capabilities
     * @param string             $context      Platform-specific context type the adapter interprets
     */
    public function setRequireCapabilities(array $capabilities, string $context = 'system', int $instanceId = 0): void {}

    /**
     * The service container.
     *
     * @throws LogicException when no container was injected: the controller
     *                        was built outside the kernel, which is what calls
     *                        {@see self::setContainer()}
     */
    protected function container(): ContainerInterface
    {
        if (!isset($this->container)) {
            throw new LogicException(sprintf(
                '%s has no service container: it was constructed outside the HTTP kernel, which is what calls '
                . 'setContainer(). Resolve it through the kernel, or call setContainer() before using it.',
                static::class,
            ));
        }

        return $this->container;
    }

    /**
     * Retrieve a service from the container safely.
     *
     * @param class-string|string $serviceName
     */
    protected function getService(string $serviceName): mixed
    {
        try {
            if ($this->container->has($serviceName)) {
                return $this->container->get($serviceName);
            }
        } catch (ContainerExceptionInterface) {
            // Intentionally suppressed — let caller handle null.
        }

        return null;
    }

    /**
     * Determine if the request expects a JSON response.
     */
    protected function isJson(): bool
    {
        if (!$this->request instanceof Request) {
            return false;
        }

        if ($this->request->isXmlHttpRequest()) {
            return true;
        }

        return str_contains((string) $this->request->headers->get('Accept', ''), 'application/json');
    }

    /**
     * Return a response based on data type and request accept header.
     *
     * @param int $status
     */
    protected function response(mixed $data, int $status = Response::HTTP_OK): JsonResponse|Response
    {
        if (is_array($data) || $this->isJson()) {
            return $this->jsonResponse($data, $status);
        }

        return new Response((string) $data, $status);
    }

    /**
     * Return a JSON response.
     *
     * @param int $status
     */
    protected function jsonResponse(mixed $data, int $status = Response::HTTP_OK): JsonResponse
    {
        return new JsonResponse($data, $status);
    }

    /**
     * Redirect to a URL.
     */
    protected function redirect(string $url, int $status = Response::HTTP_FOUND): RedirectResponse
    {
        return new RedirectResponse($url, $status);
    }

    /**
     * Redirect to a named route, as Symfony's `AbstractController::redirectToRoute()`.
     *
     * Same signature and default status (302) as Symfony. The kernel upgrades a
     * 301/302 answering an Inertia write (POST, PUT, PATCH, DELETE) to 303, so
     * an Inertia form needs no explicit status.
     *
     * @param array<string, mixed> $parameters
     *
     * @throws RouteNotFoundException when no route carries that name
     * @throws RuntimeException       when no {@see UrlGeneratorInterface} is bound
     */
    protected function redirectToRoute(string $route, array $parameters = [], int $status = Response::HTTP_FOUND): RedirectResponse
    {
        return $this->redirect($this->generateUrl($route, $parameters), $status);
    }

    /**
     * Generate a URL for a named route, as Symfony's `AbstractController::generateUrl()`.
     *
     * Requires a Symfony {@see UrlGeneratorInterface} bound in the container
     * (the standalone boot wires one over the app's RouteCollection).
     *
     * @param array<string, mixed> $parameters
     * @param int                  $referenceType one of the UrlGeneratorInterface constants
     *
     * @throws RouteNotFoundException when no route carries that name
     * @throws RuntimeException       when no {@see UrlGeneratorInterface} is bound
     */
    protected function generateUrl(string $route, array $parameters = [], int $referenceType = UrlGeneratorInterface::ABSOLUTE_PATH): string
    {
        $generator = $this->getService(UrlGeneratorInterface::class);

        if (!$generator instanceof UrlGeneratorInterface) {
            throw new RuntimeException('No UrlGeneratorInterface bound; cannot resolve route "' . $route . '".');
        }

        return $generator->generate($route, $parameters, $referenceType);
    }

    /**
     * Return a 404 exception to throw, as Symfony's `AbstractController::createNotFoundException()`.
     *
     *     throw $this->createNotFoundException('Task not found');
     *
     * The kernel answers it with a 404 and the message.
     */
    protected function createNotFoundException(string $message = 'Not Found', ?Throwable $previous = null): NotFoundHttpException
    {
        return new NotFoundHttpException($message, $previous);
    }

    /**
     * Redirect back to the referring page, defaulting to "/".
     *
     * The "G" of post-redirect-get. Defaults to 303 so the Inertia client
     * re-GETs the previous page, where {@see ShareFlashMiddleware}
     * surfaces any flashed messages/errors.
     */
    protected function redirectBack(int $status = Response::HTTP_SEE_OTHER): RedirectResponse
    {
        $target = '/';

        if ($this->request instanceof Request) {
            $target = $this->request->headers->get('referer') ?: '/';
        }

        return new RedirectResponse($target, $status);
    }

    /**
     * Queue a one-shot flash message for the next request.
     *
     * No-op when no {@see FlashBag} is bound (e.g. a stateless API host), so it
     * is always safe to call.
     */
    protected function flash(string $key, mixed $value): void
    {
        $bag = $this->getService(FlashBag::class);

        if ($bag instanceof FlashBag) {
            $bag->add($key, $value);
        }
    }

    /**
     * Whether the current request is an Inertia visit (`X-Inertia: true`).
     */
    protected function isInertiaRequest(): bool
    {
        return $this->request instanceof Request && $this->request->headers->get('X-Inertia') === 'true';
    }

    /**
     * Send the client to a named route outside the Inertia app: a 409 with
     * `X-Inertia-Location` for an Inertia visit, a plain redirect otherwise.
     *
     * Delegates to {@see InertiaAdapter::location()}.
     *
     * @param array<string, mixed> $params
     */
    protected function inertiaLocation(string $route, array $params = []): RedirectResponse|Response
    {
        return InertiaAdapter::location($route, $params);
    }

    /**
     * Redirect to a named Inertia page with 303 See Other, so the client
     * follows with a GET.
     *
     * Delegates to {@see InertiaAdapter::redirect()}.
     *
     * @param array<string, mixed> $params
     */
    protected function inertiaRedirect(string $route, array $params = []): RedirectResponse
    {
        return InertiaAdapter::redirect($route, $params);
    }

    /**
     * Hook run each time {@see self::setRequest()} binds a request.
     *
     * Fills {@see self::$params} with the query string and
     * {@see self::$payload} with the decoded body of the bound request. A host
     * adapter overrides it to set up or reset its own per-request state, and
     * calls `parent::initializeRequest()`.
     */
    protected function initializeRequest(): void
    {
        if (!$this->request instanceof Request) {
            return;
        }

        $this->params = $this->request->query->all();
        $this->payload = $this->request->getPayload()->all();
    }
}
