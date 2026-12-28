<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Form\Schema;

use BackedEnum;
use Middag\Framework\Form\Attribute\Field;
use Middag\Framework\Form\Field\GenericField;
use Middag\Ui\Form\Contract\FieldInterface;
use Middag\Ui\Shared\Enum\FieldType;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\AbstractComparison;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Composite;
use Symfony\Component\Validator\Constraints\Expression;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Constraints\When;

/**
 * Builds a form field schema from a class's `#[Field]` properties.
 *
 * Call {@see self::read()} from an `AbstractForm::schema()` to declare fields on
 * a DTO instead of hand-building them with the `FieldFactory`. Each annotated
 * property becomes a field whose name is its `#[SerializedName]`, else the
 * property name in snake_case, with
 * the type taken from the attribute or inferred from the property's PHP type.
 * The property's Symfony constraints (`#[Assert\*]`) travel with the field as
 * custom rules, so the form validator enforces them on the server; a
 * `#[Assert\NotBlank]` also marks the field required. Constraints that need the
 * object or class (a `Callback` naming a method, `Expression`, `When`, a
 * comparison with a `propertyPath`) are left out of the field: the form
 * validator sees the submitted value alone, and `#[MapRequestPayload]` still
 * applies them to the hydrated object.
 * The list of a field of choice is a `Choice` of the property, alone or inside
 * another constraint, or the cases of a property typed as a backed enum. A
 * `Choice` that only the object can read is checked there, and not by the form.
 * Results are cached per class, so reflection runs once.
 *
 * @api
 */
final class FieldSchemaReader
{
    /** @var array<class-string, list<FieldInterface>> */
    private array $cache = [];

    /**
     * @param class-string $class
     *
     * @return list<FieldInterface>
     */
    public function read(string $class): array
    {
        if (isset($this->cache[$class])) {
            return $this->cache[$class];
        }

        $fields = [];

        foreach ((new ReflectionClass($class))->getProperties() as $property) {
            $attributes = $property->getAttributes(Field::class);

            if ($attributes === []) {
                continue;
            }

            $fields[] = $this->applyConstraints($property, $this->build($property, $attributes[0]->newInstance()));
        }

        return $this->cache[$class] = $fields;
    }

    private function build(ReflectionProperty $property, Field $field): GenericField
    {
        $instance = new GenericField(
            $this->wireName($property),
            $field->type ?? $this->inferType($property),
        );

        if ($field->label !== null) {
            $instance->label($field->label, $field->domain);
        }

        if ($field->help !== null) {
            $instance->help($field->help, $field->domain);
        }

        if ($field->placeholder !== null) {
            $instance->placeholder($field->placeholder, $field->domain);
        }

        if ($field->default !== null) {
            $instance->default($field->default);
        }

        if ($field->required) {
            $instance->required();
        }

        if ($field->readonly) {
            $instance->readonly();
        }

        $enum = $this->enumOf($property);

        if ($enum !== null && ChoiceDeclaration::isChoice($instance->toDefinition()->type)) {
            $instance->casesOf($enum);
        }

        return $instance;
    }

    /**
     * @return null|class-string<BackedEnum>
     */
    private function enumOf(ReflectionProperty $property): ?string
    {
        $type = $property->getType();
        $name = $type instanceof ReflectionNamedType ? $type->getName() : '';

        return is_subclass_of($name, BackedEnum::class) ? $name : null;
    }

    /**
     * Carry the property's Symfony constraints (`#[Assert\*]`) that validate
     * the bare value as the field's custom rules, so the form validator
     * enforces them; a `NotBlank` also marks the field required.
     */
    private function applyConstraints(ReflectionProperty $property, GenericField $field): GenericField
    {
        foreach ($property->getAttributes(Constraint::class, ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
            $declared = $attribute->newInstance();
            $constraint = $this->standalone($declared, $property->getDeclaringClass()->getName());

            if (!$constraint instanceof Constraint) {
                if (ChoiceDeclaration::hasRule([$declared])) {
                    $field->choiceOfTheObject();
                }

                continue;
            }

            if ($constraint instanceof NotBlank) {
                $field->required();
            }

            $field->rule($constraint);
        }

        return $field;
    }

    /**
     * The constraint as one that validates the bare value, or null when it
     * needs the object or class it is declared on: the form validator checks
     * the submitted value alone, so those stay with `#[MapRequestPayload]`, which
     * validates the hydrated object. That is a `Callback` naming a method, an
     * `Expression` or `When`, a comparison or `Range` reading another
     * property (`propertyPath`), and a composite holding one of these. A
     * `Choice` callback naming a static method of the class is bound to it,
     * except inside a composite, which stays with the object.
     *
     * @param class-string $class
     */
    private function standalone(Constraint $constraint, string $class): ?Constraint
    {
        if ($constraint instanceof Callback) {
            // A string names a method of the object being validated.
            return is_string($constraint->callback) || $constraint->callback === null ? null : $constraint;
        }

        if ($constraint instanceof Expression || $constraint instanceof When) {
            return null;
        }

        if ($constraint instanceof AbstractComparison && $constraint->propertyPath !== null) {
            return null;
        }

        if ($constraint instanceof Range && ($constraint->minPropertyPath !== null || $constraint->maxPropertyPath !== null)) {
            return null;
        }

        if ($constraint instanceof Choice && $constraint->callback !== null && $constraint->callback !== '') {
            if (is_string($constraint->callback) && is_callable([$class, $constraint->callback])) {
                $bound = clone $constraint;
                $bound->callback = [$class, $constraint->callback];

                return $bound;
            }

            return is_callable($constraint->callback) ? $constraint : null;
        }

        if ($constraint instanceof Composite) {
            foreach ($constraint->getNestedConstraints() as $nested) {
                // Null, or a copy bound to the class, which the composite does not hold.
                if ($this->standalone($nested, $class) !== $nested) {
                    return null;
                }
            }
        }

        return $constraint;
    }

    private function inferType(ReflectionProperty $property): FieldType
    {
        $type = $property->getType();

        if (!$type instanceof ReflectionNamedType) {
            return FieldType::Text;
        }

        return match ($type->getName()) {
            'int' => FieldType::Int,
            'float' => FieldType::Float,
            'bool' => FieldType::Checkbox,
            'DateTimeInterface', 'DateTime', 'DateTimeImmutable' => FieldType::Date,
            default => FieldType::Text,
        };
    }

    /**
     * The wire name of a property: its `#[SerializedName]`, else the snake_case
     * property name. It is the name `#[MapRequestPayload]` reads through the
     * request serializer (`MetadataAwareNameConverter` over camel-to-snake), so
     * a DTO has the same names in its form and in the mapped request.
     */
    private function wireName(ReflectionProperty $property): string
    {
        $attributes = $property->getAttributes(SerializedName::class);

        if ($attributes !== []) {
            return $attributes[0]->newInstance()->serializedName;
        }

        return $this->toSnakeCase($property->getName());
    }

    private function toSnakeCase(string $name): string
    {
        $snake = preg_replace('/[A-Z]/', '_$0', $name) ?? $name;

        return strtolower(ltrim($snake, '_'));
    }
}
