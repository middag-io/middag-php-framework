<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Validation;

use DateTimeInterface;
use Middag\Framework\Form\Validation\ServerConstraints;
use ReflectionClass;
use ReflectionProperty;
use SplFileInfo;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Mapping\ClassMetadataInterface;
use Symfony\Component\Validator\Util\PropertyPath;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use UnitEnum;

/**
 * The limit of every text and list of an input that says none: the ones of a form,
 * {@see ServerConstraints::DEFAULT_MAX_LENGTH} characters and
 * {@see ServerConstraints::DEFAULT_MAX_ITEMS} items. It reads the objects, the
 * lists and the maps inside the input too, with `#[Assert\Valid]` or without.
 *
 * An `Assert\Length` or an `Assert\Count` with a `max` wins, also a larger one, and
 * so does one inside another constraint, such as `All`, `Collection` or a
 * compound. A value over the limit is reported alone: what the other constraints
 * say of it, or of what is inside it, is left out.
 *
 * @internal
 */
final class InputLimits
{
    /** The most errors one answer has, as many as the reading of the types collects. */
    private const int MAX_ERRORS = 50;

    /** @var array<int, true> by the id of the object, which the input keeps alive */
    private array $seen = [];

    private readonly ConstraintViolationList $over;

    private function __construct(
        private readonly ValidatorInterface $validator,
        private readonly bool $dropsUndeclared,
    ) {
        $this->over = new ConstraintViolationList();
    }

    /**
     * The violations with the ones of the limits.
     *
     * @param array<Constraint> $constraints     the ones of the whole value
     * @param bool              $dropsUndeclared whether a key that a `Collection` does not declare never reaches the action, and so has no limit
     */
    public static function complete(ConstraintViolationListInterface $violations, ValidatorInterface $validator, mixed $value, array $constraints = [], bool $dropsUndeclared = false): ConstraintViolationListInterface
    {
        $limits = new self($validator, $dropsUndeclared);
        $limits->read($value, $constraints, '');

        if (count($limits->over) === 0) {
            return $violations;
        }

        $complete = new ConstraintViolationList();

        foreach ($violations as $violation) {
            if (!$limits->isOver($violation->getPropertyPath())) {
                $complete->add($violation);
            }
        }

        $complete->addAll($limits->over);

        return $complete;
    }

    private function isOver(string $path): bool
    {
        foreach ($this->over as $violation) {
            $over = $violation->getPropertyPath();

            if ($path === $over || $over === '' || str_starts_with($path, $over . '[') || str_starts_with($path, $over . '.')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<Constraint> $constraints
     */
    private function read(mixed $value, array $constraints, string $path): void
    {
        if (count($this->over) >= self::MAX_ERRORS) {
            return;
        }

        if (is_string($value)) {
            $this->readText($value, $constraints, $path);
        } elseif (is_array($value)) {
            $this->readList($value, $this->onTheValue($constraints), $path);
        } elseif (is_object($value)) {
            $this->readObject($value, $path);
        }
    }

    /**
     * @param array<Constraint> $constraints
     */
    private function readText(string $text, array $constraints, string $path): void
    {
        // A text never has more characters than bytes.
        if (strlen($text) <= ServerConstraints::DEFAULT_MAX_LENGTH || $this->hasMax($this->onTheValue($constraints), Assert\Length::class)) {
            return;
        }

        $this->measure($text, ServerConstraints::longest(ServerConstraints::DEFAULT_MAX_LENGTH, [$text]), $path);
    }

    /**
     * @param array<array-key, mixed> $list
     * @param list<Constraint>        $constraints
     */
    private function readList(array $list, array $constraints, string $path): void
    {
        $collections = array_filter($constraints, static fn (Constraint $constraint): bool => $constraint instanceof Assert\Collection);

        if ($this->dropsUndeclared && $collections !== []) {
            $list = array_intersect_key($list, array_replace(...array_map(static fn (Assert\Collection $collection): array => $collection->fields, array_values($collections))));
        }

        if (count($list) > ServerConstraints::DEFAULT_MAX_ITEMS && !$this->hasMax($constraints, Assert\Count::class)) {
            $this->measure($list, new Assert\Count(max: ServerConstraints::DEFAULT_MAX_ITEMS), $path);

            return;
        }

        foreach ($list as $key => $element) {
            if (is_string($key) && strlen($key) > ServerConstraints::DEFAULT_MAX_LENGTH) {
                // The path of what is inside would repeat the key.
                $this->measure($key, ServerConstraints::longest(ServerConstraints::DEFAULT_MAX_LENGTH, [$key]), $path);

                continue;
            }

            $this->read($element, $this->onTheElement($constraints, $key), $path . '[' . $key . ']');
        }
    }

    private function readObject(object $object, string $path): void
    {
        if ($object instanceof UnitEnum || $object instanceof DateTimeInterface || $object instanceof SplFileInfo || isset($this->seen[spl_object_id($object)])) {
            return;
        }

        $this->seen[spl_object_id($object)] = true;
        $metadata = $this->validator->hasMetadataFor($object) ? $this->validator->getMetadataFor($object) : null;

        foreach ($this->propertiesOf($object) as $property) {
            $constraints = [];

            foreach ($metadata instanceof ClassMetadataInterface ? $metadata->getPropertyMetadata($property->getName()) : [] as $member) {
                array_push($constraints, ...$member->getConstraints());
            }

            $this->read($property->getValue($object), $constraints, PropertyPath::append($path, $property->getName()));
        }
    }

    /**
     * The properties that hold a value, the private ones of a parent too.
     *
     * @return iterable<ReflectionProperty>
     */
    private function propertiesOf(object $object): iterable
    {
        for ($class = new ReflectionClass($object); $class instanceof ReflectionClass && !$class->isInternal(); $class = $class->getParentClass()) {
            foreach ($class->getProperties() as $property) {
                // A property that a hook computes holds nothing (PHP 8.4).
                $isComputed = method_exists($property, 'isVirtual') && $property->isVirtual();

                if ($property->getDeclaringClass()->getName() === $class->getName() && !$property->isStatic() && !$isComputed && $property->isInitialized($object)) {
                    yield $property;
                }
            }
        }
    }

    private function measure(mixed $value, Constraint $limit, string $path): void
    {
        $this->over->addAll($this->validator->startContext()->atPath($path)->validate($value, $limit)->getViolations());
    }

    /**
     * @param list<Constraint>         $constraints
     * @param class-string<Constraint> $kind
     */
    private function hasMax(array $constraints, string $kind): bool
    {
        foreach ($constraints as $constraint) {
            if (($constraint instanceof Assert\Length || $constraint instanceof Assert\Count) && $constraint instanceof $kind && $constraint->max !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * The constraints that read the value itself: the ones inside another are
     * taken out of it, but for the two that read what is inside a list.
     *
     * @param array<Constraint> $constraints
     *
     * @return list<Constraint>
     */
    private function onTheValue(array $constraints): array
    {
        $flat = [];

        foreach ($constraints as $constraint) {
            if ($constraint instanceof Assert\Composite && !$constraint instanceof Assert\All && !$constraint instanceof Assert\Collection) {
                array_push($flat, ...$this->onTheValue($constraint->getNestedConstraints()));
            } else {
                $flat[] = $constraint;
            }
        }

        return $flat;
    }

    /**
     * @param list<Constraint> $constraints the ones of the list
     *
     * @return array<Constraint>
     */
    private function onTheElement(array $constraints, int|string $key): array
    {
        $element = [];

        foreach ($constraints as $constraint) {
            if ($constraint instanceof Assert\All) {
                array_push($element, ...array_values($constraint->getNestedConstraints()));
            } elseif ($constraint instanceof Assert\Collection && isset($constraint->fields[$key])) {
                $element[] = $constraint->fields[$key];
            }
        }

        return $element;
    }
}
