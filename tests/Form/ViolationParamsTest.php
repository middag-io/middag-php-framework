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

use Middag\Framework\Form\ConditionEvaluator;
use Middag\Framework\Form\FieldFactory;
use Middag\Framework\Form\FormValidator;
use Middag\Framework\Form\Validation\PatternCompiler;
use Middag\Framework\Form\Validation\ViolationMessages;
use Middag\Framework\Form\Validation\ViolationPrivacy;
use Middag\Framework\Form\Validation\WholeValuePattern;
use Middag\Framework\Form\Validation\WholeValuePatternValidator;
use Middag\Framework\Tests\Form\Fixture\PrivateViolations;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use Middag\Ui\Form\FieldMessage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\Validation;

/**
 * A violation reaches the client as a {@see FieldMessage} whose params are
 * keyed by placeholder name, with none of the delimiters Symfony uses:
 * `{{ limit }}` is `limit` and `%count%` is `count`.
 *
 * @internal
 */
#[CoversClass(ViolationMessages::class)]
#[CoversClass(FormValidator::class)]
#[CoversClass(WholeValuePatternValidator::class)]
#[CoversClass(ViolationPrivacy::class)]
final class ViolationParamsTest extends TestCase
{
    #[Test]
    public function aLengthViolationGivesTheLimitWithoutDelimiters(): void
    {
        $message = $this->messageFor(FieldFactory::text('name')->max(3), 'abcdef');

        self::assertSame('validation.length.too_long', $message->key);
        self::assertSame('validators', $message->domain);
        self::assertSame(3, $message->params['limit']);
        self::assertSame(3, $message->params['count']);
    }

    #[Test]
    public function noParamKeyCarriesADelimiter(): void
    {
        $message = $this->messageFor(FieldFactory::text('name')->max(3), 'abcdef');

        foreach (array_keys($message->params) as $key) {
            self::assertMatchesRegularExpression('/^[a-z][a-z0-9_]*$/', (string) $key);
        }
    }

    #[Test]
    public function aRangeStyleViolationKeepsItsNamedParams(): void
    {
        $message = $this->messageFor(FieldFactory::integer('qty')->min(5), '4');

        self::assertSame('validation.greater_than_or_equal', $message->key);
        self::assertSame('5', $message->params['compared_value']);
        self::assertArrayNotHasKey('{{ compared_value }}', $message->params);
    }

    #[Test]
    public function aBlankViolationCarriesNoParams(): void
    {
        $message = $this->messageFor(FieldFactory::text('name')->required(), '');

        self::assertSame('validation.not_blank', $message->key);
        self::assertSame([], $message->params);
        self::assertSame(['message', 'key', 'domain'], array_keys($message->jsonSerialize()));
    }

    #[Test]
    public function thePostedValueNeverReachesTheParams(): void
    {
        foreach ([FieldFactory::password('secret'), FieldFactory::text('name')] as $field) {
            $message = $this->messageFor($field->max(3), 'hunter2-posted');

            self::assertSame('validation.length.too_long', $message->key);
            self::assertArrayNotHasKey('value', $message->params, $field->name());
            self::assertSame(3, $message->params['limit']);
            self::assertStringNotContainsString('hunter2-posted', (string) json_encode($message));
        }
    }

    #[Test]
    public function theParamsOfACustomRuleAreNamedToo(): void
    {
        $message = $this->messageFor(FieldFactory::text('name')->rule(new Assert\Choice(choices: ['a', 'b'])), 'c');

        self::assertSame('validation.choice', $message->key);
        foreach (array_keys($message->params) as $key) {
            self::assertStringNotContainsString('{', (string) $key);
            self::assertStringNotContainsString('%', (string) $key);
        }
    }

    #[Test]
    public function aConfirmationComparisonNeverEchoesThePostedValue(): void
    {
        $form = new class {
            #[Assert\NotBlank]
            public string $password = 'hunter2-posted';

            #[Assert\EqualTo(propertyPath: 'password')]
            public string $confirm = 'other';
        };

        $violations = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($form);
        self::assertCount(1, $violations);
        $message = (new ViolationMessages(new ViolationKeyMap()))->fieldMessage($violations[0]);

        self::assertArrayNotHasKey('compared_value', $message->params);
        self::assertArrayNotHasKey('compared_value_type', $message->params);
        self::assertStringNotContainsString('hunter2-posted', (string) json_encode($message));
    }

    #[Test]
    public function anAtLeastOneOfMessageCarriesNoNestedMessageWithTheSecret(): void
    {
        $message = (new ViolationMessages(new ViolationKeyMap()))->fieldMessage(PrivateViolations::atLeastOneOf());

        self::assertSame('This value should satisfy at least one of the following constraints:', $message->message);
        self::assertStringNotContainsString(PrivateViolations::SECRET, (string) json_encode($message));
    }

    #[Test]
    public function aBicAgainstAnotherFieldNamesTheFieldAndDropsItsValue(): void
    {
        $message = (new ViolationMessages(new ViolationKeyMap()))->fieldMessage(PrivateViolations::bicAgainstAnotherField());

        self::assertSame('This Business Identifier Code (BIC) is not associated with IBAN iban.', $message->message);
        self::assertArrayNotHasKey('iban', $message->params);
        self::assertStringNotContainsString('DE89370400440532013000', (string) json_encode($message));
    }

    #[Test]
    public function aFileViolationNeverCarriesTheClientFileName(): void
    {
        $message = (new ViolationMessages(new ViolationKeyMap()))->fieldMessage(PrivateViolations::fileWithClientName());

        self::assertArrayNotHasKey('name', $message->params);
        self::assertArrayNotHasKey('extension', $message->params);
        self::assertStringNotContainsString(PrivateViolations::FILE_SECRET, (string) json_encode($message));
    }

    /**
     * The parser error of a Yaml and the syntax error of an ExpressionSyntax
     * quote the posted text.
     */
    #[Test]
    public function aParserErrorNeverCarriesThePostedText(): void
    {
        foreach ([PrivateViolations::yamlError(), PrivateViolations::expressionSyntaxError()] as $violation) {
            $message = (new ViolationMessages(new ViolationKeyMap()))->fieldMessage($violation);

            self::assertStringNotContainsString(PrivateViolations::SECRET, (string) json_encode($message));
        }
    }

    #[Test]
    public function theFileNameMasksLeaveTheSameNamesOfAnotherConstraintAlone(): void
    {
        $message = (new ViolationMessages(new ViolationKeyMap()))->fieldMessage(PrivateViolations::nameOfAnotherConstraint());

        self::assertSame('The section title is required (core).', $message->message);
        self::assertSame('title', $message->params['name'] ?? null);
        self::assertSame('core', $message->params['extension'] ?? null);
    }

    #[Test]
    public function aMaskedMessageIsStillTranslatedByTheBoundTranslator(): void
    {
        $translator = new Translator('pt_BR');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', ['This value should be equal to {{ compared_value }}.' => 'Este valor deve ser igual a {{ compared_value }}.'], 'pt_BR', 'validators');

        $form = new class {
            #[Assert\NotBlank]
            public string $password = 'hunter2-posted';

            #[Assert\EqualTo(propertyPath: 'password')]
            public string $confirm = 'other';
        };

        $violations = Validation::createValidatorBuilder()->enableAttributeMapping()->setTranslator($translator)->setTranslationDomain('validators')->getValidator()->validate($form);
        self::assertCount(1, $violations);
        $message = (new ViolationMessages(new ViolationKeyMap(), translator: $translator))->fieldMessage($violations[0]);

        self::assertSame('Este valor deve ser igual a password.', $message->message);
        self::assertStringNotContainsString('hunter2-posted', (string) json_encode($message));
    }

    #[Test]
    public function aPatternViolationNamesTheFieldPatternNotTheCompiledOne(): void
    {
        foreach (['^[a-z]+$', 'a/b'] as $pattern) {
            $message = $this->messageFor(FieldFactory::text('code')->pattern($pattern), 'ZZZ-no');

            self::assertSame('validation.regex', $message->key);
            self::assertSame($pattern, $message->params['pattern']);
            self::assertStringNotContainsString('(*UTF)', (string) json_encode($message));
        }

        // The non-UTF-8 refusal reads the same.
        $message = $this->messageFor(FieldFactory::text('code')->pattern('.*'), "bad\xff");
        self::assertSame('validation.regex', $message->key);
        self::assertSame('.*', $message->params['pattern']);
    }

    #[Test]
    public function aFileViolationNeverShowsTheServerTempPath(): void
    {
        $violation = new ConstraintViolation(
            'The file "/tmp/phpAbC123" is not readable.',
            'The file "{{ file }}" is not readable.',
            ['{{ file }}' => '/tmp/phpAbC123'],
            null,
            'doc',
            null,
            null,
            File::NOT_READABLE_ERROR,
        );
        $message = (new ViolationMessages(new ViolationKeyMap()))->fieldMessage($violation);

        self::assertArrayNotHasKey('file', $message->params);
        self::assertStringNotContainsString('/tmp/phpAbC123', (string) json_encode($message));
    }

    #[Test]
    public function maskingNeverDamagesTheDigitsOfAConstant(): void
    {
        $violations = Validation::createValidator()->validate(1, new Assert\GreaterThan(10));
        $message = (new ViolationMessages(new ViolationKeyMap()))->fieldMessage($violations[0]);

        self::assertSame('This value should be greater than 10.', $message->message);
        self::assertSame('10', $message->params['compared_value']);
    }

    #[Test]
    public function aRangeLimitReadFromAnotherFieldIsNeverEchoed(): void
    {
        $range = static fn (array $args): object => new class($args) {
            public string $start = '4242';

            public string $end = '9191';

            #[Assert\Range(minPropertyPath: 'start', maxPropertyPath: 'end')]
            public int $qty = 1;

            public function __construct(array $args = [])
            {
                $this->qty = $args['qty'];
            }
        };

        foreach ([1, 99999] as $qty) {
            $violations = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($range(['qty' => $qty]));
            self::assertCount(1, $violations);
            $message = (new ViolationMessages(new ViolationKeyMap()))->fieldMessage($violations[0]);
            $json = (string) json_encode($message);

            self::assertStringNotContainsString('4242', $json);
            self::assertStringNotContainsString('9191', $json);
            self::assertStringContainsString('start', $message->message);
            self::assertStringContainsString('end', $message->message);
            foreach (['min', 'max', 'limit'] as $name) {
                self::assertArrayNotHasKey($name, $message->params);
            }
        }
    }

    #[Test]
    public function aRangeLimitOfOneFieldNamesThatFieldOnly(): void
    {
        $form = new class {
            public string $start = '4242';

            #[Assert\Range(minPropertyPath: 'start', max: 5000)]
            public int $qty = 1;
        };
        $violations = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($form);
        $message = (new ViolationMessages(new ViolationKeyMap()))->fieldMessage($violations[0]);

        self::assertStringNotContainsString('4242', (string) json_encode($message));
        self::assertStringContainsString('start', $message->message);
    }

    #[Test]
    public function aConstantRangeKeepsItsNumbers(): void
    {
        $violations = Validation::createValidator()->validate(9, new Assert\Range(min: 1, max: 5));
        $message = (new ViolationMessages(new ViolationKeyMap()))->fieldMessage($violations[0]);

        self::assertSame('This value should be between 1 and 5.', $message->message);
        self::assertSame(1, $message->params['min']);
        self::assertSame(5, $message->params['max']);
    }

    #[Test]
    public function aCustomMessageNeverRendersAPrivatePlaceholder(): void
    {
        $violation = new ConstraintViolation(
            'Bad /tmp/phpAbC123',
            'Bad {{ file }}',
            ['{{ file }}' => '/tmp/phpAbC123'],
            null,
            'doc',
            null,
            null,
            File::NOT_READABLE_ERROR,
        );
        $message = (new ViolationMessages(new ViolationKeyMap()))->fieldMessage($violation);
        self::assertStringNotContainsString('/tmp/phpAbC123', $message->message);

        $withValue = new ConstraintViolation('Bad hunter2-posted', 'Bad {{ value }}', ['{{ value }}' => 'hunter2-posted'], null, 'name', 'hunter2-posted');
        self::assertStringNotContainsString('hunter2-posted', (new ViolationMessages(new ViolationKeyMap()))->fieldMessage($withValue)->message);
    }

    #[Test]
    public function aCustomPatternMessageShowsTheFieldPatternNeverTheCompiledOne(): void
    {
        $constraint = new WholeValuePattern(PatternCompiler::compile('^[a-z]+$'), '^[a-z]+$');
        $constraint->message = 'Use {{ pattern }}';

        $violations = Validation::createValidator()->validate('ZZZ-no', $constraint);
        $message = (new ViolationMessages(new ViolationKeyMap()))->fieldMessage($violations[0]);

        self::assertSame('Use ^[a-z]+$', $message->message);
        self::assertStringNotContainsString('(*UTF)', (string) json_encode($message));
    }

    private function messageFor(object $field, string $value): FieldMessage
    {
        $name = $field->name();
        $errors = (new FormValidator(new ConditionEvaluator(), Validation::createValidator(), new ViolationMessages(new ViolationKeyMap())))->validate([$field], [$name => $value]);

        self::assertArrayHasKey($name, $errors);
        $message = $errors[$name];
        self::assertInstanceOf(FieldMessage::class, $message);

        return $message;
    }
}
