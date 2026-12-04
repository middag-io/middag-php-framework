<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Form;

use Middag\Framework\Form\Validation\FieldConstraintsMap;
use Middag\Framework\Form\Validation\PatternCompiler;
use Middag\Ui\Form\FieldConstraints;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionNamedType;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validation;

/**
 * The Symfony constraint behind each key of the ui `FieldConstraints`, one test
 * per row, and no key the ui schema lacks.
 *
 * @internal
 */
#[CoversClass(FieldConstraintsMap::class)]
final class FieldConstraintsMappingTest extends TestCase
{
    #[Test]
    public function requiredIsNotBlank(): void
    {
        $constraints = FieldConstraintsMap::map(new FieldConstraints(required: true));

        self::assertCount(1, $constraints);
        self::assertInstanceOf(Assert\NotBlank::class, $constraints[0]);
        self::assertSame([], FieldConstraintsMap::map(new FieldConstraints()));
    }

    #[Test]
    public function minIsGreaterThanOrEqual(): void
    {
        $constraints = FieldConstraintsMap::map(new FieldConstraints(min: 3));

        self::assertCount(1, $constraints);
        self::assertInstanceOf(Assert\GreaterThanOrEqual::class, $constraints[0]);
        self::assertSame(3, $constraints[0]->value);
        self::assertSame(0, $this->violations(Validation::createValidator()->validate(3, $constraints)));
        self::assertSame(1, $this->violations(Validation::createValidator()->validate(2, $constraints)));
    }

    #[Test]
    public function maxIsLessThanOrEqual(): void
    {
        $constraints = FieldConstraintsMap::map(new FieldConstraints(max: 3));

        self::assertCount(1, $constraints);
        self::assertInstanceOf(Assert\LessThanOrEqual::class, $constraints[0]);
        self::assertSame(3, $constraints[0]->value);
        self::assertSame(0, $this->violations(Validation::createValidator()->validate(3, $constraints)));
        self::assertSame(1, $this->violations(Validation::createValidator()->validate(4, $constraints)));
    }

    #[Test]
    public function minLengthIsLengthMin(): void
    {
        $constraints = FieldConstraintsMap::map(new FieldConstraints(minLength: 2));

        self::assertCount(1, $constraints);
        self::assertInstanceOf(Assert\Length::class, $constraints[0]);
        self::assertSame(2, $constraints[0]->min);
        self::assertNull($constraints[0]->max);
    }

    #[Test]
    public function maxLengthIsLengthMax(): void
    {
        $constraints = FieldConstraintsMap::map(new FieldConstraints(maxLength: 4));

        self::assertCount(1, $constraints);
        self::assertInstanceOf(Assert\Length::class, $constraints[0]);
        self::assertSame(4, $constraints[0]->max);
        self::assertNull($constraints[0]->min);
    }

    #[Test]
    public function patternIsARegexOverTheWholeValueWithoutDelimiters(): void
    {
        $constraints = FieldConstraintsMap::map(new FieldConstraints(pattern: '[a-z]+'));

        self::assertCount(1, $constraints);
        self::assertInstanceOf(Assert\Regex::class, $constraints[0]);
        self::assertSame(PatternCompiler::compile('[a-z]+'), $constraints[0]->pattern);

        $validator = Validation::createValidator();
        self::assertSame(0, $this->violations($validator->validate('abc', $constraints)));
        self::assertSame(1, $this->violations($validator->validate('abc1', $constraints)));
    }

    #[Test]
    public function stepIsAMultipleCountedFromMinOrZero(): void
    {
        $validator = Validation::createValidator();

        $fromZero = FieldConstraintsMap::map(new FieldConstraints(step: '5'));
        self::assertCount(1, $fromZero);
        self::assertSame(0, $this->violations($validator->validate(15, $fromZero)));
        self::assertSame(1, $this->violations($validator->validate(16, $fromZero)));

        $fromMin = FieldConstraintsMap::map(new FieldConstraints(min: 2, step: '5'));
        self::assertSame(0, $this->violations($validator->validate(7, $fromMin)));
        self::assertSame(1, $this->violations($validator->validate(5, $fromMin)));
    }

    #[Test]
    public function aStepThatIsNotAPositiveNumberAddsNothing(): void
    {
        self::assertSame([], FieldConstraintsMap::map(new FieldConstraints(step: 'any')));
        self::assertSame([], FieldConstraintsMap::map(new FieldConstraints(step: '0')));
        self::assertSame([], FieldConstraintsMap::map(new FieldConstraints(step: '-1')));
    }

    #[Test]
    public function everyKeyOfTheUiSchemaHasARowAndNoOtherKeyIsRead(): void
    {
        $schemaKeys = array_keys(FieldConstraints::jsonSchema()['oneOf'][0]['properties']);

        // The class the map reads has exactly these properties (snake/camel as on the wire).
        $properties = [];
        foreach ((new ReflectionClass(FieldConstraints::class))->getProperties() as $property) {
            $properties[] = $property->getName();
        }

        sort($schemaKeys);
        sort($properties);
        self::assertSame($schemaKeys, $properties);

        // One non-empty mapping per key.
        $rows = [
            'required' => new FieldConstraints(required: true),
            'min' => new FieldConstraints(min: 1),
            'max' => new FieldConstraints(max: 1),
            'minLength' => new FieldConstraints(minLength: 1),
            'maxLength' => new FieldConstraints(maxLength: 1),
            'pattern' => new FieldConstraints(pattern: 'a'),
            'step' => new FieldConstraints(step: '1'),
        ];
        self::assertSame($schemaKeys, array_values(array_intersect($schemaKeys, array_keys($rows))));

        foreach ($rows as $key => $constraints) {
            $mapped = FieldConstraintsMap::map($constraints);
            self::assertNotSame([], $mapped, $key);
        }

        // The parameters of map() are typed as the ui class declares them.
        $parameter = (new ReflectionClass(FieldConstraintsMap::class))->getMethod('map')->getParameters()[0]->getType();
        self::assertInstanceOf(ReflectionNamedType::class, $parameter);
        self::assertSame(FieldConstraints::class, $parameter->getName());
    }

    private function violations(iterable $violations): int
    {
        return count([...$violations]);
    }
}
