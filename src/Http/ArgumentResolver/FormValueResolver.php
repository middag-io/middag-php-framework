<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\ArgumentResolver;

use Middag\Framework\Http\Request\RequestPayload;
use Middag\Ui\Form\Contract\FormInterface;
use Psr\Container\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Exception\NearMissValueResolverException;

/**
 * Resolves an argument whose type is a form class.
 *
 * The form is a new instance from the locator of services tagged
 * `middag.form` (a non-shared service, so every resolution has fresh state).
 * On a request method that is not safe it is hydrated with the request
 * payload and validated; on a safe method the empty form is returned. It never
 * throws for invalid input: the form carries its errors and the controller
 * decides what to do with them.
 *
 * @api
 */
final readonly class FormValueResolver implements ValueResolverInterface
{
    /** The tag that marks a form service. */
    public const string TAG = 'middag.form';

    /**
     * @internal only the kernel builds it
     */
    public function __construct(
        private ContainerInterface $locator,
    ) {}

    /**
     * @return list<FormInterface>
     */
    public function resolve(Request $request, ArgumentMetadata $argument): array
    {
        $type = $argument->getType();

        if ($argument->isVariadic() || $type === null || !is_a($type, FormInterface::class, true)) {
            return [];
        }

        if (!$this->locator->has($type)) {
            throw new NearMissValueResolverException(sprintf('Cannot resolve form "%s" for argument $%s: it is not registered in the "%s" locator. Register it as a service; a class implementing "%s" is tagged automatically when it is discovered.', $type, $argument->getName(), self::TAG, FormInterface::class));
        }

        $form = $this->locator->get($type);
        assert($form instanceof FormInterface);

        if (!$request->isMethodSafe()) {
            // What was uploaded comes apart from the rest, and is validated with
            // it. A file input left empty sends nothing.
            $files = array_filter($request->files->all(), static fn (mixed $file): bool => $file !== null);
            $form->hydrate(array_replace(RequestPayload::body($request), $files));
            $form->validate();
        }

        return [$form];
    }
}
