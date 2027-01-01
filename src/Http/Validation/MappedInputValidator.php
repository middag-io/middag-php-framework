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

use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\GroupSequence;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Validator\Mapping\ClassMetadataInterface;
use Symfony\Component\Validator\Mapping\MetadataInterface;
use Symfony\Component\Validator\Validator\ContextualValidatorInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The validator of the container, for what `#[MapRequestPayload]` and
 * `#[MapQueryString]` read: it also gives each text and list the limit that its
 * constraints do not say ({@see InputLimits}).
 *
 * It is not the `validator` service: an object that the application checks by
 * itself has only the limits that it says.
 *
 * @internal
 */
final readonly class MappedInputValidator implements ValidatorInterface
{
    public function __construct(private ValidatorInterface $validator) {}

    public function validate(mixed $value, array|Constraint|null $constraints = null, array|GroupSequence|string|null $groups = null): ConstraintViolationListInterface
    {
        $over = InputLimits::over($this->validator, $value, is_array($constraints) ? $constraints : array_filter([$constraints]));

        if (count($over) === 0) {
            return $this->validator->validate($value, $constraints, $groups);
        }

        $violations = $this->rest($over, $value, $groups);
        $violations->addAll($over);

        return $violations;
    }

    public function validateProperty(object $object, string $propertyName, array|GroupSequence|string|null $groups = null): ConstraintViolationListInterface
    {
        return $this->validator->validateProperty($object, $propertyName, $groups);
    }

    public function validatePropertyValue(object|string $objectOrClass, string $propertyName, mixed $value, array|GroupSequence|string|null $groups = null): ConstraintViolationListInterface
    {
        return $this->validator->validatePropertyValue($objectOrClass, $propertyName, $value, $groups);
    }

    public function startContext(): ContextualValidatorInterface
    {
        return $this->validator->startContext();
    }

    public function inContext(ExecutionContextInterface $context): ContextualValidatorInterface
    {
        return $this->validator->inContext($context);
    }

    public function getMetadataFor(mixed $value): MetadataInterface
    {
        return $this->validator->getMetadataFor($value);
    }

    public function hasMetadataFor(mixed $value): bool
    {
        return $this->validator->hasMetadataFor($value);
    }

    /**
     * What the rules say of the properties that have nothing over the limit. A
     * rule of the whole object is left for when it has none.
     *
     * @param null|array<GroupSequence|string>|GroupSequence|string $groups
     */
    private function rest(ConstraintViolationListInterface $over, mixed $value, array|GroupSequence|string|null $groups, string $path = ''): ConstraintViolationList
    {
        $violations = new ConstraintViolationList();
        $names = InputLimits::under($over, $path);

        if ($names === null) {
            return $violations;
        }

        if (is_array($value)) {
            // The list of `#[MapRequestPayload(type: ...)]`.
            foreach ($value as $key => $item) {
                $place = $path . '[' . $key . ']';
                $violations->addAll(isset($names[$key])
                    ? $this->rest($over, $item, $groups, $place)
                    : $this->validator->startContext()->atPath($place)->validate($item, null, $groups)->getViolations());
            }
        } elseif (is_object($value) && $this->validator->hasMetadataFor($value)) {
            $metadata = $this->validator->getMetadataFor($value);

            foreach ($metadata instanceof ClassMetadataInterface ? $metadata->getConstrainedProperties() : [] as $property) {
                if (!isset($names[$property])) {
                    $violations->addAll($this->validator->startContext()->atPath($path)->validateProperty($value, $property, $groups)->getViolations());
                }
            }
        }

        return $violations;
    }
}
