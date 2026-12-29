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

use Middag\Framework\Form\Validation\ServerConstraints;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Mapping\ClassMetadataInterface;
use Symfony\Component\Validator\Util\PropertyPath;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The limit of every text and list of an input that says none: the ones of a form,
 * {@see ServerConstraints::DEFAULT_MAX_LENGTH} characters and
 * {@see ServerConstraints::DEFAULT_MAX_ITEMS} items. It reads the objects, the
 * lists and the maps inside the input too, with `#[Assert\Valid]` or without. What an
 * object of a class of PHP keeps (`ArrayObject`, `stdClass`) is not read.
 *
 * An `Assert\Length` or an `Assert\Count` with a larger `max` wins, also one inside
 * another constraint, such as `All`, `Collection` or a compound. A smaller one is
 * left to the validator, because it may be of a group or of a condition that does
 * not run.
 *
 * It runs before the rules of the input, and they do not read a value over the limit.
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
     * What is over the limit.
     *
     * @param array<Constraint> $constraints     the ones of the whole value
     * @param bool              $dropsUndeclared whether a key that a `Collection` does not declare never reaches the action, and so has no limit
     */
    public static function over(ValidatorInterface $validator, mixed $value, array $constraints = [], bool $dropsUndeclared = false): ConstraintViolationList
    {
        $limits = new self($validator, $dropsUndeclared);
        $limits->read($value, $constraints, '');

        return $limits->over;
    }

    /**
     * The property or the key right under `$path` that has something over the limit,
     * as true for each name; null when the value at `$path` is over it.
     *
     * @return null|array<array-key, true>
     */
    public static function under(ConstraintViolationListInterface $over, string $path = ''): ?array
    {
        $names = [];

        foreach ($over as $violation) {
            if ($violation->getPropertyPath() === $path) {
                return null;
            }

            if (str_starts_with($violation->getPropertyPath(), $path) && preg_match('/^(?:\[([^\]]*)\]|\.?([^.\[]+))/', substr($violation->getPropertyPath(), \strlen($path)), $name) === 1) {
                $names[$name[2] ?? $name[1]] = true;
            }
        }

        return $names;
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
        $max = $this->largest($this->onTheValue($constraints), Assert\Length::class, ServerConstraints::DEFAULT_MAX_LENGTH);

        // A text never has more characters than bytes.
        if (strlen($text) > $max) {
            $this->measure($text, ServerConstraints::longest($max, [$text]), $path);
        }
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

        $max = $this->largest($constraints, Assert\Count::class, ServerConstraints::DEFAULT_MAX_ITEMS);

        if (count($list) > $max) {
            $this->measure($list, new Assert\Count(max: $max), $path);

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
        // An object may point back to the one that has it.
        if (isset($this->seen[spl_object_id($object)])) {
            return;
        }

        $this->seen[spl_object_id($object)] = true;
        $metadata = $this->validator->hasMetadataFor($object) ? $this->validator->getMetadataFor($object) : null;

        // What the object holds: a private property of a parent too, and not one that
        // has no value yet or that a hook computes.
        foreach (get_mangled_object_vars($object) as $name => $value) {
            $property = substr((string) $name, (int) strrpos("\0" . $name, "\0"));
            $constraints = [];

            foreach ($metadata instanceof ClassMetadataInterface ? $metadata->getPropertyMetadata($property) : [] as $member) {
                array_push($constraints, ...$member->getConstraints());
            }

            $this->read($value, $constraints, PropertyPath::append($path, $property));
        }
    }

    private function measure(mixed $value, Constraint $limit, string $path): void
    {
        $this->over->addAll($this->validator->startContext()->atPath($path)->validate($value, $limit)->getViolations());
    }

    /**
     * The largest `max` of the ones declared, and never less than the default one.
     *
     * @param list<Constraint>         $constraints
     * @param class-string<Constraint> $kind
     *
     * @return positive-int
     */
    private function largest(array $constraints, string $kind, int $default): int
    {
        $max = $default;

        foreach ($constraints as $constraint) {
            if (($constraint instanceof Assert\Length || $constraint instanceof Assert\Count) && $constraint instanceof $kind) {
                $max = max($max, (int) $constraint->max);
            }
        }

        return max(1, $max);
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
