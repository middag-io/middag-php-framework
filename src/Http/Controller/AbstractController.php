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
use Middag\Framework\Http\Request\ExpectsJson;
use Middag\Framework\Http\Security\RefererTarget;
use Middag\Framework\Http\Security\TargetPath;
use Middag\Framework\Http\Serializer\ResponseNormalizer;
use Middag\Framework\Http\Session\FlashShareListener;
use Psr\Container\ContainerInterface;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Service\Attribute\Required;
use Symfony\Contracts\Service\ServiceSubscriberInterface;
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
abstract class AbstractController implements ControllerInterface, ServiceSubscriberInterface
{
    /**
     * The subscribed services; read it through {@see self::container()}.
     */
    protected ?ContainerInterface $container = null;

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
     * Inject the service container and return the previous one, as Symfony's
     * `AbstractController::setContainer()`.
     *
     * It only stores the container: the request state comes from
     * {@see self::setRequest()}.
     */
    #[Required]
    public function setContainer(ContainerInterface $container): ?ContainerInterface
    {
        $previous = $this->container;
        $this->container = $container;

        return $previous;
    }

    /**
     * The services the base helpers read, as Symfony's
     * `AbstractController::getSubscribedServices()`: all optional, keyed by
     * class. A subclass adds its own with
     * `array_merge(parent::getSubscribedServices(), [...])`.
     *
     * @return array<string, string>
     */
    public static function getSubscribedServices(): array
    {
        return [
            UrlGeneratorInterface::class => '?' . UrlGeneratorInterface::class,
            RequestStack::class => '?' . RequestStack::class,
        ];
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
     * method; a host adapter overrides it to apply its page setup, and calls it
     * from its own flow or before rendering. Access is decided by the gate
     * before the controller runs: a controller declares `#[Auth]` and carries
     * no access code.
     */
    public function handle(): void {}

    /**
     * The container the base helpers read: the subscribed services.
     *
     * @throws LogicException when no container was set: the controller was built outside the kernel's resolver and is not registered as a service subscriber
     */
    final protected function container(): ContainerInterface
    {
        if (!$this->container instanceof ContainerInterface) {
            throw new LogicException(sprintf(
                '"%s" has no container set: it was built outside the controller resolver and is not registered as a service subscriber. Call setContainer() or register it as a service.',
                static::class,
            ));
        }

        return $this->container;
    }

    /**
     * Determine if the request expects a JSON response.
     */
    protected function isJson(): bool
    {
        return $this->request instanceof Request && ExpectsJson::check($this->request);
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
        return new JsonResponse(ResponseNormalizer::normalize($data), $status);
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
     * an Inertia form needs no explicit status. Any other write keeps the 302:
     * a client follows it with the same method for PUT, PATCH and DELETE, so
     * pass {@see Response::HTTP_SEE_OTHER} when the target must be re-fetched
     * with GET.
     *
     * @param array<string, mixed> $parameters
     *
     * @throws RouteNotFoundException when no route carries that name
     * @throws LogicException         when no {@see UrlGeneratorInterface} is subscribed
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
     * @throws LogicException         when no {@see UrlGeneratorInterface} is subscribed
     */
    protected function generateUrl(string $route, array $parameters = [], int $referenceType = UrlGeneratorInterface::ABSOLUTE_PATH): string
    {
        $container = $this->container();
        $generator = $container->has(UrlGeneratorInterface::class) ? $container->get(UrlGeneratorInterface::class) : null;

        if (!$generator instanceof UrlGeneratorInterface) {
            throw new LogicException('No UrlGeneratorInterface is subscribed; cannot resolve route "' . $route . '".');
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
     * Redirect back to the referring page.
     *
     * The "G" of post-redirect-get. Defaults to 303 so the Inertia client
     * re-GETs the previous page, where {@see FlashShareListener}
     * surfaces any flashed messages/errors.
     *
     * The `Referer` is followed only when it is absolute and has the scheme,
     * host and port of the current request, and only its path and query are
     * used, after the local-path rule of {@see TargetPath::pull()}: a single
     * leading `/`, no `//`, no `\`, no control character. A foreign host, a
     * relative or missing `Referer` and a path that fails the rule all go to
     * `$fallback`.
     */
    protected function redirectBack(int $status = Response::HTTP_SEE_OTHER, string $fallback = '/'): RedirectResponse
    {
        $target = $this->request instanceof Request ? RefererTarget::resolve($this->request, $fallback) : $fallback;

        return new RedirectResponse($target, $status);
    }

    /**
     * Queue a one-shot flash message for the next request.
     *
     * It writes to the flash bag of the session the request carries
     * (`RequestStack::getCurrentRequest()->getSession()->getFlashBag()`), the
     * one the session listener attached and the flash sharing step reads.
     * `add()` appends, so two calls for a level give a list of two messages. It
     * throws when there is no session, as Symfony's `addFlash()` does.
     *
     * @throws LogicException when the current request has no session
     */
    protected function flash(string $key, mixed $value): void
    {
        $container = $this->container();
        $stack = $container->has(RequestStack::class) ? $container->get(RequestStack::class) : null;
        $request = $stack instanceof RequestStack ? $stack->getCurrentRequest() : null;

        if (!$request instanceof Request || !$request->hasSession()) {
            throw new LogicException('There is no session on the current request; cannot flash "' . $key . '".');
        }

        $session = $request->getSession();

        if (!$session instanceof FlashBagAwareSessionInterface) {
            throw new LogicException('The session of the current request has no flash bag; cannot flash "' . $key . '".');
        }

        $session->getFlashBag()->add($key, $value);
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
        return InertiaAdapter::location($route, $params, $this->request);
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
     * {@see self::$payload} with the decoded body of the bound request. A body
     * that is neither a form nor JSON, and says so, is a 415. A host
     * adapter overrides it to set up or reset its own per-request state, and
     * calls `parent::initializeRequest()`.
     */
    protected function initializeRequest(): void
    {
        if (!$this->request instanceof Request) {
            return;
        }

        $this->params = $this->request->query->all();
        $this->payload = $this->decodedBody($this->request);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws JsonException                     when a body that is JSON, or that does not say what it is, cannot be read
     * @throws UnsupportedMediaTypeHttpException when the body says that it is something else, such as XML
     */
    private function decodedBody(Request $request): array
    {
        try {
            return $request->getPayload()->all();
        } catch (JsonException $jsonException) {
            $type = (string) $request->headers->get('Content-Type');

            if ($type === '' || stripos($type, 'json') !== false) {
                throw $jsonException;
            }

            throw new UnsupportedMediaTypeHttpException('The body is neither a form nor JSON.', $jsonException);
        }
    }
}
