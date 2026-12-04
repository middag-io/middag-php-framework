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
use Middag\Framework\Form\Validation\ViolationMessages;
use Middag\Ui\Form\FieldMessage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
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
        $message = (new ViolationMessages())->fieldMessage($violations[0]);

        self::assertArrayNotHasKey('compared_value', $message->params);
        self::assertArrayNotHasKey('compared_value_type', $message->params);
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
        $message = (new ViolationMessages())->fieldMessage($violation);

        self::assertArrayNotHasKey('file', $message->params);
        self::assertStringNotContainsString('/tmp/phpAbC123', (string) json_encode($message));
    }

    #[Test]
    public function maskingNeverDamagesTheDigitsOfAConstant(): void
    {
        $violations = Validation::createValidator()->validate(1, new Assert\GreaterThan(10));
        $message = (new ViolationMessages())->fieldMessage($violations[0]);

        self::assertSame('This value should be greater than 10.', $message->message);
        self::assertSame('10', $message->params['compared_value']);
    }

    private function messageFor(object $field, string $value): FieldMessage
    {
        $name = $field->name();
        $errors = (new FormValidator(new ConditionEvaluator(), Validation::createValidator()))->validate([$field], [$name => $value]);

        self::assertArrayHasKey($name, $errors);
        $message = $errors[$name];
        self::assertInstanceOf(FieldMessage::class, $message);

        return $message;
    }
}
