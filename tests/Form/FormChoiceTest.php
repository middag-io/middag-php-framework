<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Form;

use InvalidArgumentException;
use Middag\Framework\Form\ConditionEvaluator;
use Middag\Framework\Form\Contract\FormValidatorInterface;
use Middag\Framework\Form\EntitySourceRegistry;
use Middag\Framework\Form\Field\AbstractField;
use Middag\Framework\Form\Field\EntityPickerField;
use Middag\Framework\Form\Field\GenericField;
use Middag\Framework\Form\Field\SelectField;
use Middag\Framework\Form\FieldFactory;
use Middag\Framework\Form\FormValidator;
use Middag\Framework\Form\Renderer\InertiaFieldMapper;
use Middag\Framework\Form\Schema\ChoiceDeclaration;
use Middag\Framework\Form\Validation\ViolationMessages;
use Middag\Framework\Kernel\FrameworkDefaults;
use Middag\Framework\Tests\Form\Fixture\StudentSource;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use Middag\Ui\Form\FieldMessage;
use Middag\Ui\Shared\Enum\FieldType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validation;

/**
 * FW-003: the server checks the option that was chosen, whatever the browser
 * sent.
 *
 * @internal
 */
#[CoversClass(FormValidator::class)]
#[CoversClass(ChoiceDeclaration::class)]
#[CoversClass(EntityPickerField::class)]
final class FormChoiceTest extends TestCase
{
    private StudentSource $students;

    protected function setUp(): void
    {
        $this->students = new StudentSource();
    }

    #[Test]
    public function aPickerAcceptsOnlyWhatItsSourceAllowsInTheScopeOfTheField(): void
    {
        $field = $this->picker()->scope(['school' => 1]);

        self::assertSame([], $this->errors($field, '10'));
        self::assertSame([], $this->errors($field, 10));

        $refused = [
            'another school' => '20',
            'another customer' => '30',
            'not active' => '11',
            'does not exist' => '99',
            'not an id' => '10abc',
        ];

        foreach ($refused as $case => $value) {
            $error = $this->errors($field, $value)['choice'] ?? null;
            self::assertInstanceOf(FieldMessage::class, $error, $case);
            self::assertEquals($this->errors($field, '99')['choice'] ?? null, $error, $case . ': the same answer as one that does not exist');
            self::assertSame('validation.choice', $error->key);
        }
    }

    #[Test]
    public function eachValueOfAListIsChecked(): void
    {
        $field = $this->picker();

        self::assertSame([], $this->errors($field, ['10', '20']));
        self::assertArrayHasKey('choice', $this->errors($field, ['10', '30']));
        self::assertArrayHasKey('choice', $this->errors($field, ['10', ['30']]));
    }

    #[Test]
    public function whatTheRecordHoldsIsAcceptedAsItWasAndAnythingElseIsChecked(): void
    {
        $fields = [
            'source' => $this->picker()->scope(['school' => 1]),
            'list' => FieldFactory::select('choice')->options(['10' => 'Ana']),
            'loaded list' => FieldFactory::select('choice')->optionsFrom(static fn (): array => ['10' => 'Ana']),
            'radio' => FieldFactory::radio('choice')->options(['10' => 'Ana']),
            'rule' => FieldFactory::select('choice')->rule(new Assert\Choice(choices: ['10'])),
            'rule with a callback' => FieldFactory::select('choice')->rule(new Assert\Choice(callback: static fn (): array => ['10'])),
            'rule inside another' => FieldFactory::select('choice')->rule(new Assert\Sequentially([new Assert\Choice(choices: ['10'])])),
        ];

        foreach ($fields as $case => $field) {
            self::assertArrayHasKey('choice', $this->errors($field, '11'), $case . ': the form says nothing of the record');

            $field->saved(11, null);

            foreach (['11', 11, '10'] as $accepted) {
                self::assertSame([], $this->errors($field, $accepted), $case);
            }

            foreach (['20', '30', '99', '011', '11.0', true, ['11', '20']] as $refused) {
                self::assertArrayHasKey('choice', $this->errors($field, $refused), $case . ': ' . json_encode($refused));
            }

            self::assertArrayHasKey('choice', $this->errors($field->mustChooseAgain(), '11'), $case . ': the field asks for another choice');
            self::assertSame([], $this->errors($field, '10'), $case);
            self::assertSame([], $this->errors($field->mustChooseAgain(false), '11'), $case);
        }
    }

    #[Test]
    public function inAListWhatWasThereStaysAndWhatIsNewIsChecked(): void
    {
        $fields = [
            'source' => $this->picker()->scope(['school' => 1]),
            'list' => FieldFactory::multiselect('choice')->options(['10' => 'Ana', '12' => 'Eva']),
            'rule of the list' => FieldFactory::multiselect('choice')->rule(new Assert\Choice(choices: ['10', '12'], multiple: true)),
            'rule of each value' => FieldFactory::multiselect('choice')->rule(new Assert\All([new Assert\Choice(choices: ['10', '12'])])),
        ];

        foreach ($fields as $case => $field) {
            $field->saved(11, 99);

            self::assertSame([], $this->errors($field, ['11', '99']), $case);
            self::assertSame([], $this->errors($field, ['99', '10']), $case . ': one was taken out and one was added');

            foreach ([['11', '20'], ['20', '11'], ['11', '99', '10', '30'], ['11', ['11']]] as $refused) {
                self::assertArrayHasKey('choice', $this->errors($field, $refused), $case . ': ' . json_encode($refused));
            }

            self::assertArrayHasKey('choice', $this->errors($field->mustChooseAgain(), ['10', '11']), $case);
        }
    }

    #[Test]
    public function whatIsKeptStillCountsInTheLimitsOfTheField(): void
    {
        $rule = FieldFactory::multiselect('choice')->rule(new Assert\Choice(choices: ['10', '12'], multiple: true, max: 2))->saved(11);
        $list = FieldFactory::multiselect('choice')->options(['10' => 'Ana', '12' => 'Eva'])->maxItems(2)->saved(11);

        foreach ([$rule, $list] as $field) {
            self::assertSame([], $this->errors($field, ['11', '10']));
            self::assertArrayHasKey('choice', $this->errors($field, ['11', '10', '12']));
        }
    }

    #[Test]
    public function theSourceIsAskedOnlyWhatIsNewAndIsToldWhatTheRecordHolds(): void
    {
        $field = $this->picker()->scope(['school' => 1])->saved(11);

        self::assertSame([], $this->errors($field, ['11']));
        self::assertSame(0, $this->students->lookups);

        self::assertSame([], $this->errors($field, ['11', '10']));
        self::assertSame(1, $this->students->lookups);
        self::assertSame([11], $this->students->asked?->saved);

        self::assertEquals($this->errors($field, ['99']), $this->errors($field, ['20']), 'the same answer as one that does not exist');
    }

    #[Test]
    public function aScopeTheSourceDoesNotKnowIsRefusedAndNeverIgnored(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown scope: class');

        $this->errors($this->picker()->scope(['class' => 3]), '10');
    }

    #[Test]
    public function aPickerWithNoRegisteredSourceAcceptsNoValue(): void
    {
        self::assertArrayHasKey('choice', $this->errors(FieldFactory::entityPicker('choice'), '10'));
        self::assertArrayHasKey('choice', $this->errors(FieldFactory::entityPicker('choice')->source('unknown'), '10'));
        self::assertArrayHasKey('choice', $this->validator(null)->validate([$this->picker()], ['choice' => '10']));
    }

    #[Test]
    #[DataProvider('choiceTypes')]
    public function aFieldOfChoiceWithNoListAcceptsNoValue(FieldType $type): void
    {
        $value = $type === FieldType::Multiselect ? ['a'] : 'a';

        self::assertArrayHasKey('choice', $this->errors(new GenericField('choice', $type), $value));
        self::assertSame([], $this->errors((new SelectField('choice', $type))->options(['a' => 'A']), $value));
        self::assertArrayHasKey('choice', $this->errors((new SelectField('choice', $type))->options(['b' => 'B']), $value));
    }

    /**
     * @return iterable<string, array{FieldType}>
     */
    public static function choiceTypes(): iterable
    {
        foreach ([FieldType::Select, FieldType::NativeSelect, FieldType::Multiselect, FieldType::Radio, FieldType::Autocomplete, FieldType::EntityPicker] as $type) {
            yield $type->value => [$type];
        }
    }

    #[Test]
    public function anEmptyValueIsNotLookedUp(): void
    {
        foreach ([null, '', [], ['']] as $empty) {
            self::assertSame([], $this->errors($this->picker(), $empty));
        }

        self::assertSame([], $this->errors(new GenericField('choice', FieldType::Select), ''));
        self::assertSame(0, $this->students->lookups);

        $error = $this->errors($this->picker()->required(), '')['choice'] ?? null;
        self::assertInstanceOf(FieldMessage::class, $error);
        self::assertSame('validation.not_blank', $error->key);
    }

    #[Test]
    public function aLoadedListIsRunAndChecked(): void
    {
        $field = FieldFactory::select('choice')->optionsFrom(static fn (): array => [['value' => 7, 'label' => 'Seven']]);

        self::assertSame([], $this->errors($field, '7'));
        self::assertArrayHasKey('choice', $this->errors($field, '8'));
        self::assertArrayHasKey('choice', $this->errors(FieldFactory::select('choice')->optionsFrom(static fn (): array => []), '7'));
    }

    #[Test]
    public function aChoiceRuleIsTheListOfTheField(): void
    {
        $one = (new GenericField('choice', FieldType::Select))->rule(new Assert\Choice(choices: ['a', 'b']));
        $many = (new GenericField('choice', FieldType::Multiselect))->rule(new Assert\All([new Assert\Choice(choices: ['a', 'b'])]));

        self::assertSame([], $this->errors($one, 'a'));
        self::assertArrayHasKey('choice', $this->errors($one, 'c'));
        self::assertSame([], $this->errors($many, ['a', 'b']));
        self::assertArrayHasKey('choice', $this->errors($many, ['a', 'c']));
    }

    #[Test]
    public function tagsAreTypedByThePersonAndAreNotChecked(): void
    {
        self::assertSame([], $this->errors(new GenericField('choice', FieldType::Tags), ['anything']));
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function theScopeTakesOnlyNamesAndIds(): void
    {
        foreach ([['school' => null], ['school' => ''], [5]] as $scope) {
            try {
                // @phpstan-ignore argument.type (the wrong shape is the case)
                $this->picker()->scope($scope);
                self::fail('A scope with no limit was accepted.');
            } catch (InvalidArgumentException) {
            }
        }
    }

    #[Test]
    public function theScopeAndTheSavedValueDoNotGoToTheBrowser(): void
    {
        $field = $this->picker()->scope(['school' => 4242])->saved(4343)->mustChooseAgain();
        $node = json_encode((new InertiaFieldMapper())->map($field->toDefinition()), JSON_THROW_ON_ERROR);

        self::assertStringNotContainsString('4242', $node);
        self::assertStringNotContainsString('4343', $node);
    }

    #[Test]
    public function theContainerGivesTheBoundRegistryToTheValidator(): void
    {
        $container = new ContainerBuilder();
        $container->register(StudentSource::class, StudentSource::class);
        $container->register(EntitySourceRegistry::class, EntitySourceRegistry::class)
            ->addMethodCall('register', ['students', new Reference(StudentSource::class)]);
        FrameworkDefaults::register($container);
        $container->getAlias(FormValidatorInterface::class)->setPublic(true);
        $container->compile();

        $validator = $container->get(FormValidatorInterface::class);
        self::assertInstanceOf(FormValidatorInterface::class, $validator);

        $field = $this->picker()->scope(['school' => 1]);
        self::assertSame([], $validator->validate([$field], ['choice' => '10']));
        self::assertArrayHasKey('choice', $validator->validate([$field], ['choice' => '20']));
    }

    private function picker(): EntityPickerField
    {
        return FieldFactory::entityPicker('choice')->source('students');
    }

    /**
     * @return array<string, mixed>
     */
    private function errors(AbstractField $field, mixed $value): array
    {
        $registry = new EntitySourceRegistry();
        $registry->register('students', $this->students);

        return $this->validator($registry)->validate([$field], ['choice' => $value]);
    }

    private function validator(?EntitySourceRegistry $sources): FormValidator
    {
        return new FormValidator(new ConditionEvaluator(), Validation::createValidator(), new ViolationMessages(new ViolationKeyMap()), sources: $sources);
    }
}
