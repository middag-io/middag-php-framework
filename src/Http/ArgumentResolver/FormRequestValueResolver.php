<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\ArgumentResolver;

use Middag\Framework\Http\Contract\FormRequestInterface;
use Middag\Framework\Http\Request\AbstractFormRequest;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use Psr\Container\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Exception\NearMissValueResolverException;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Resolves an argument whose type is a form request class.
 *
 * The form request is a new instance from the locator of services tagged
 * `middag.form_request`, so it can take constructor dependencies. The request
 * reaches it through `initialize(Request)` (a service cannot be built with the
 * request), then `validate()` runs before the action: the action only ever
 * sees a request that passed. A failure is the `MiddagValidationException`
 * that `validate()` throws.
 *
 * @internal
 */
final readonly class FormRequestValueResolver implements ValueResolverInterface
{
    /** The tag that marks a form request service. */
    public const string TAG = 'middag.form_request';

    public function __construct(
        private ContainerInterface $locator,
        private ViolationKeyMap $keyMap,
        private ?ValidatorInterface $validator = null,
        private ?TranslatorInterface $translator = null,
    ) {}

    /**
     * @return list<FormRequestInterface>
     */
    public function resolve(Request $request, ArgumentMetadata $argument): array
    {
        $type = $argument->getType();

        if ($argument->isVariadic() || $type === null || !is_a($type, FormRequestInterface::class, true)) {
            return [];
        }

        if (!$this->locator->has($type)) {
            throw new NearMissValueResolverException(sprintf('Cannot resolve form request "%s" for argument $%s: it is not registered in the "%s" locator. Register it as a service; a class implementing "%s" is tagged automatically when it is discovered.', $type, $argument->getName(), self::TAG, FormRequestInterface::class));
        }

        $formRequest = $this->locator->get($type);
        assert($formRequest instanceof FormRequestInterface);

        if ($this->validator instanceof ValidatorInterface && $formRequest instanceof AbstractFormRequest) {
            $formRequest->useValidator($this->validator, $this->keyMap, $this->translator);
        }

        $formRequest->initialize($request);
        $formRequest->validate();

        return [$formRequest];
    }
}
