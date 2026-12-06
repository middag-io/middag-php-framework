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

use DateTimeImmutable;
use Middag\Framework\Form\Attribute\Field;
use Middag\Framework\Form\ConditionEvaluator;
use Middag\Framework\Form\FormValidator;
use Middag\Framework\Form\Schema\FieldSchemaReader;
use Middag\Framework\Form\Validation\ViolationMessages;
use Middag\Framework\Kernel\FrameworkDefaults;
use Middag\Framework\Tests\Fixture\Container\PublishForTestPass;
use Middag\Framework\Tests\Form\Fixture\ProfileDto;
use Middag\Framework\Tests\Form\Fixture\StatusDto;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use Middag\Ui\Form\Contract\FieldInterface;
use Middag\Ui\Form\FieldDefinition;
use Middag\Ui\Form\FieldMessage;
use Middag\Ui\Shared\Enum\FieldType;
use Middag\Ui\Shared\ValueObject\Translatable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\CamelCaseToSnakeCaseNameConverter;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validation;

/**
 * #[Field] turns DTO properties into a form field schema: name in snake_case,
 * type explicit or inferred, only annotated properties included.
 *
 * @internal
 */
#[CoversClass(FieldSchemaReader::class)]
#[CoversClass(Field::class)]
#[CoversClass(FrameworkDefaults::class)]
final class FieldSchemaReaderTest extends TestCase
{
    public function testBuildsSchemaFromAnnotatedProperties(): void
    {
        $fields = (new FieldSchemaReader())->read(ProfileDto::class);

        $definitions = [];
        foreach ($fields as $field) {
            $definition = $field->toDefinition();
            $definitions[$definition->name] = $definition;
        }

        // Only annotated properties, names mapped to snake_case, declaration order.
        self::assertSame(['full_name', 'email', 'age', 'active'], array_keys($definitions));
        self::assertArrayNotHasKey('internal', $definitions);
    }

    public function testTypeIsExplicitOrInferredFromThePropertyType(): void
    {
        $definitions = $this->definitionsByName();

        self::assertSame(FieldType::Text, $definitions['full_name']->type);   // inferred: string
        self::assertSame(FieldType::Email, $definitions['email']->type);      // explicit
        self::assertSame(FieldType::Int, $definitions['age']->type);          // inferred: int
        self::assertSame(FieldType::Checkbox, $definitions['active']->type);  // inferred: bool
    }

    public function testSettersFromTheAttributeAreApplied(): void
    {
        $definitions = $this->definitionsByName();

        self::assertInstanceOf(Translatable::class, $definitions['full_name']->label);
        self::assertTrue($definitions['full_name']->constraints->required);
        self::assertFalse($definitions['email']->constraints->required);
    }

    public function testWiredContainerResolvesTheReader(): void
    {
        $container = new ContainerBuilder();
        FrameworkDefaults::register($container);
        PublishForTestPass::publish($container, FieldSchemaReader::class);
        $container->compile();

        self::assertInstanceOf(FieldSchemaReader::class, $container->get(FieldSchemaReader::class));
    }

    public function testReadIsCachedPerClass(): void
    {
        $reader = new FieldSchemaReader();

        // Second read returns the exact same materialised list (reflection runs once).
        self::assertSame($reader->read(ProfileDto::class), $reader->read(ProfileDto::class));
    }

    public function testEveryAttributeSetterIsApplied(): void
    {
        $dto = new class {
            #[Field(label: 'f.name', help: 'f.help', placeholder: 'f.ph', default: 'seed', required: true, readonly: true)]
            public string $name = '';
        };

        $definition = (new FieldSchemaReader())->read($dto::class)[0]->toDefinition();

        self::assertNotNull($definition->label);
        self::assertNotNull($definition->help);
        self::assertSame('seed', $definition->default);
        self::assertTrue($definition->constraints->required);
        self::assertTrue($definition->attributes['readonly']);
        self::assertSame(['key' => 'f.ph', 'component' => ''], $definition->attributes['placeholder']);
    }

    public function testTypeInferenceCoversFloatDateAndUntyped(): void
    {
        $dto = new class {
            #[Field]
            public float $ratio = 0.0;

            #[Field]
            public ?DateTimeImmutable $when = null;

            #[Field]
            public $loose; // no PHP type → falls back to TEXT
        };

        $types = [];
        foreach ((new FieldSchemaReader())->read($dto::class) as $field) {
            $definition = $field->toDefinition();
            $types[$definition->name] = $definition->type;
        }

        self::assertSame(FieldType::Float, $types['ratio']);
        self::assertSame(FieldType::Date, $types['when']);
        self::assertSame(FieldType::Text, $types['loose']);
    }

    public function testPropertyConstraintsAreEnforcedByTheFormValidator(): void
    {
        $dto = new class {
            #[Field]
            #[Assert\Email]
            #[Assert\Length(max: 20)]
            public string $email = '';

            #[Field]
            #[Assert\NotBlank]
            public string $name = '';
        };

        $fields = (new FieldSchemaReader())->read($dto::class);
        $validator = new FormValidator(new ConditionEvaluator(), Validation::createValidator(), new ViolationMessages(new ViolationKeyMap()));

        self::assertTrue($fields[1]->toDefinition()->constraints->required);

        $errors = $validator->validate($fields, ['email' => 'not-an-email', 'name' => '']);

        self::assertInstanceOf(FieldMessage::class, $errors['email']);
        self::assertSame('validation.email', $errors['email']->key);
        self::assertInstanceOf(FieldMessage::class, $errors['name']);
        self::assertSame('validation.not_blank', $errors['name']->key);
        self::assertSame([], $validator->validate($fields, ['email' => 'ada@example.com', 'name' => 'Ada']));
    }

    public function testAFormEncodedIntegerPassesATypeConstraint(): void
    {
        $dto = new class {
            #[Field]
            #[Assert\Type('integer')]
            #[Assert\Range(min: 18)]
            public int $age = 0;
        };

        $fields = (new FieldSchemaReader())->read($dto::class);
        $validator = new FormValidator(new ConditionEvaluator(), Validation::createValidator(), new ViolationMessages(new ViolationKeyMap()));

        self::assertSame([], $validator->validate($fields, ['age' => '42']));

        $errors = $validator->validate($fields, ['age' => '12']);
        self::assertInstanceOf(FieldMessage::class, $errors['age']);
        self::assertSame('validation.range.too_low', $errors['age']->key);

        $errors = $validator->validate($fields, ['age' => 'abc']);
        self::assertArrayHasKey('age', $errors);
    }

    public function testAChoiceCallbackNamingAStaticMethodIsBoundToTheClass(): void
    {
        $fields = (new FieldSchemaReader())->read(StatusDto::class);
        $validator = new FormValidator(new ConditionEvaluator(), Validation::createValidator(), new ViolationMessages(new ViolationKeyMap()));

        self::assertSame([], $validator->validate($fields, ['status' => 'open']));

        $errors = $validator->validate($fields, ['status' => 'bogus']);
        self::assertInstanceOf(FieldMessage::class, $errors['status']);
        self::assertSame('validation.choice', $errors['status']->key);
    }

    public function testConstraintsThatNeedTheObjectAreLeftToTheHydratedDto(): void
    {
        $dto = new class {
            #[Field]
            public string $password = '';

            #[Field]
            #[Assert\EqualTo(propertyPath: 'password')]
            #[Assert\Callback('checkRepeat')]
            #[Assert\Sequentially([new Assert\NotNull(), new Assert\NotEqualTo(propertyPath: 'password')])]
            #[Assert\Length(min: 3)]
            public string $repeat = '';

            public function checkRepeat(): void {}
        };

        $fields = (new FieldSchemaReader())->read($dto::class);
        $rules = $fields[1]->toDefinition()->attributes['custom_rules'] ?? [];

        self::assertIsArray($rules);
        self::assertCount(1, $rules);
        self::assertInstanceOf(Assert\Length::class, $rules[0]);
        self::assertSame([], (new FormValidator(new ConditionEvaluator(), Validation::createValidator(), new ViolationMessages(new ViolationKeyMap())))->validate($fields, ['password' => 'secret', 'repeat' => 'other']));
    }

    public function testSerializedNameWinsThenSnakeCaseAndMapRequestPayloadReadsTheSameName(): void
    {
        $dto = new class {
            #[Field]
            public string $fullName = '';

            #[Field]
            #[SerializedName('mail')]
            public string $emailAddress = '';

            #[Field]
            #[SerializedName('x_ref')]
            public int $someReference = 0;
        };

        $names = array_map(static fn (FieldInterface $field): string => $field->toDefinition()->name, (new FieldSchemaReader())->read($dto::class));

        self::assertSame(['full_name', 'mail', 'x_ref'], $names);

        // The request serializer (FW-019) reads the same wire names.
        $converter = new MetadataAwareNameConverter(new ClassMetadataFactory(new AttributeLoader()), new CamelCaseToSnakeCaseNameConverter());
        self::assertSame(
            $names,
            array_map(static fn (string $property): string => $converter->normalize($property, $dto::class), ['fullName', 'emailAddress', 'someReference']),
        );
    }

    /**
     * @return array<string, FieldDefinition>
     */
    private function definitionsByName(): array
    {
        $definitions = [];
        foreach ((new FieldSchemaReader())->read(ProfileDto::class) as $field) {
            $definition = $field->toDefinition();
            $definitions[$definition->name] = $definition;
        }

        return $definitions;
    }
}
