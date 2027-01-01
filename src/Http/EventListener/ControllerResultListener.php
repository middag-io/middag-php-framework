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

use JsonSerializable;
use LogicException;
use Middag\Framework\Http\Inertia\InertiaResponse;
use Psr\Http\Message\ResponseInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ViewEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Turns a controller result into a response on `kernel.view`.
 *
 * An `array`, a `JsonSerializable` or a plain object becomes a
 * `JsonResponse` (an object without `jsonSerialize()` is encoded through its
 * public properties). A PSR-7 response becomes the response, with its status, its
 * headers and its cookies. `null`, a scalar or a string is not handled: the kernel
 * then throws `ControllerDoesNotReturnResponseException`, so a forgotten
 * `return` is a loud error and never a 200 with an empty body. An
 * `InertiaResponse` that reaches it, because the kernel has no Inertia
 * configuration, throws a `LogicException` and is never encoded as JSON.
 *
 * @api
 */
#[AsEventListener(event: KernelEvents::VIEW, priority: 0)]
final class ControllerResultListener
{
    public function __invoke(ViewEvent $event): void
    {
        $result = $event->getControllerResult();

        if ($result instanceof InertiaResponse) {
            throw new LogicException('An Inertia response reached the JSON conversion: the kernel has no Inertia configuration, so no Inertia listener renders it.');
        }

        if ($result instanceof ResponseInterface) {
            $event->setResponse((new HttpFoundationFactory())->createResponse($result));

            return;
        }

        if (is_array($result) || $result instanceof JsonSerializable || is_object($result)) {
            $event->setResponse(new JsonResponse($result));
        }
    }
}
