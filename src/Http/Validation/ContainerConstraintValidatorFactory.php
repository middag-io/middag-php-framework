<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Validation;

use Psr\Container\ContainerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\NotBlankValidator;
use Symfony\Component\Validator\ConstraintValidatorFactoryInterface;
use Symfony\Component\Validator\ConstraintValidatorInterface;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\ValidatorException;

/**
 * A constraint validator factory backed by a container: a validator that is a
 * service (tagged `validator.constraint_validator`, or autoconfigured from
 * {@see ConstraintValidatorInterface}) gets its dependencies injected. A
 * validator that is not a service is instantiated without arguments, as
 * Symfony's default factory does. The one of `NotBlank` is
 * {@see VisibleTextNotBlankValidator}, unless a service has its name.
 *
 * The container is a locator of the tagged validators, never the full
 * container.
 *
 * @internal
 */
final class ContainerConstraintValidatorFactory implements ConstraintValidatorFactoryInterface
{
    /** @var array<string, ConstraintValidatorInterface> keyed by what the constraint names: a validator class, or the id of a tagged service */
    private array $validators = [];

    public function __construct(private readonly ContainerInterface $validatorLocator) {}

    public function getInstance(Constraint $constraint): ConstraintValidatorInterface
    {
        $name = $constraint->validatedBy();

        if (isset($this->validators[$name])) {
            return $this->validators[$name];
        }

        if ($this->validatorLocator->has($name)) {
            $validator = $this->validatorLocator->get($name);
        } elseif ($name === NotBlankValidator::class) {
            $validator = new VisibleTextNotBlankValidator();
        } elseif (class_exists($name)) {
            $validator = new $name();
        } else {
            throw new ValidatorException(sprintf('The constraint validator "%s" does not exist and is not a service.', $name));
        }

        if (!$validator instanceof ConstraintValidatorInterface) {
            throw new UnexpectedTypeException($validator, ConstraintValidatorInterface::class);
        }

        return $this->validators[$name] = $validator;
    }
}
