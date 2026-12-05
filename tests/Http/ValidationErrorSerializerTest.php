<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http;

use InvalidArgumentException;
use Middag\Framework\Http\Validation\ValidationErrorBag;
use Middag\Framework\Http\ValidationErrorSerializer;
use Middag\Framework\Translation\MessageWithDefault;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use Middag\Framework\Translation\TranslationProbeInterface;
use Middag\Ui\Form\FieldMessage;
use Middag\Ui\Form\FormErrors;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Constraints\EqualTo;
use Symfony\Component\Validator\Constraints\GreaterThan;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validation;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @internal
 */
#[CoversClass(ValidationErrorSerializer::class)]
final class ValidationErrorSerializerTest extends TestCase
{
    #[Test]
    public function fallsBackToDefaultMessageWhenNoCatalogueResolvesTheKey(): void
    {
        $serializer = ValidationErrorSerializer::standalone();

        $out = $serializer->serialize([
            'agent_id' => new MessageWithDefault('validation.type', 'validators', ['type' => 'numeric'], 'This value should be of type numeric.'),
        ]);

        self::assertSame([
            'agent_id' => [
                'message' => 'This value should be of type numeric.',
                'key' => 'validation.type',
                'domain' => 'validators',
                'params' => ['type' => 'numeric'],
            ],
        ], $out);
    }

    #[Test]
    public function thePostedValueIsNeverOnTheWire(): void
    {
        $violation = new ConstraintViolation('This value is too long.', 'This value is too long.', ['{{ value }}' => '"hunter2-posted"', '{{ limit }}' => '3'], null, 'secret', 'hunter2-posted', null, null, new Length(max: 3));
        $errors = (new ValidationErrorBag(new ViolationKeyMap()))->fromViolations(new ConstraintViolationList([$violation]));
        $serializer = ValidationErrorSerializer::standalone();

        $out = $serializer->serialize($errors);
        $flashed = json_encode($serializer->formErrors($errors));

        self::assertArrayNotHasKey('value', $out['secret']['params']);
        self::assertSame('3', $out['secret']['params']['limit']);
        self::assertStringNotContainsString('hunter2-posted', (string) json_encode($out));
        self::assertStringNotContainsString('hunter2-posted', (string) $flashed);
    }

    #[Test]
    public function aComparisonWithAConstantKeepsItsComparedValueAsTheFormEngineDoes(): void
    {
        $violation = new ConstraintViolation(
            'This value should be greater than 18.',
            'This value should be greater than {{ compared_value }}.',
            ['{{ value }}' => '12', '{{ compared_value }}' => '18', '{{ compared_value_type }}' => 'int'],
            null,
            'age',
            12,
            null,
            null,
            new GreaterThan(18),
        );
        $out = ValidationErrorSerializer::standalone()->serialize((new ValidationErrorBag(new ViolationKeyMap()))->fromViolations(new ConstraintViolationList([$violation])));

        self::assertSame('18', $out['age']['params']['compared_value']);
        self::assertArrayNotHasKey('value', $out['age']['params']);
    }

    #[Test]
    public function theComparedFieldValueIsNeverOnTheWire(): void
    {
        $constraint = new EqualTo(propertyPath: 'password');
        $violation = new ConstraintViolation(
            'This value should be equal to "hunter2-posted".',
            'This value should be equal to {{ compared_value }}.',
            ['{{ value }}' => '"typo-confirmation"', '{{ compared_value }}' => '"hunter2-posted"', '{{ compared_value_type }}' => 'string', '{{ compared_value_path }}' => 'password'],
            null,
            'passwordConfirmation',
            'typo-confirmation',
            null,
            null,
            $constraint,
        );
        $errors = (new ValidationErrorBag(new ViolationKeyMap()))->fromViolations(new ConstraintViolationList([$violation]));
        $serializer = ValidationErrorSerializer::standalone();

        $out = $serializer->serialize($errors);
        $flashed = (string) json_encode($serializer->formErrors($errors));
        $body = (string) json_encode($out);

        self::assertArrayNotHasKey('compared_value', $out['password_confirmation']['params']);
        self::assertSame('password', $out['password_confirmation']['params']['compared_value_path']);
        self::assertSame('This value should be equal to password.', $out['password_confirmation']['message']);
        self::assertStringNotContainsString('hunter2-posted', $body);
        self::assertStringNotContainsString('hunter2-posted', $flashed);
        self::assertStringNotContainsString('typo-confirmation', $body);
        self::assertStringNotContainsString('typo-confirmation', $flashed);
    }

    #[Test]
    public function aRangeLimitReadFromAnotherFieldIsNeverOnTheWireNorInTheText(): void
    {
        foreach ([1, 99999] as $qty) {
            $form = new class($qty) {
                public string $start = '4242';

                public string $end = '9191';

                public function __construct(
                    #[Range(minPropertyPath: 'start', maxPropertyPath: 'end')]
                    public int $qty,
                ) {}
            };
            $violations = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($form);
            self::assertCount(1, $violations);
            $errors = (new ValidationErrorBag(new ViolationKeyMap()))->fromViolations($violations);
            $serializer = ValidationErrorSerializer::standalone();
            $out = $serializer->serialize($errors);

            foreach ([(string) json_encode($out), (string) json_encode($serializer->formErrors($errors))] as $json) {
                self::assertStringNotContainsString('4242', $json);
                self::assertStringNotContainsString('9191', $json);
            }

            self::assertStringContainsString('start', $out['qty']['message']);
            self::assertStringContainsString('end', $out['qty']['message']);
            foreach (['min', 'max', 'limit'] as $name) {
                self::assertArrayNotHasKey($name, $out['qty']['params']);
            }
        }
    }

    #[Test]
    public function aConstantRangeKeepsItsNumbersOnTheWire(): void
    {
        $violations = Validation::createValidator()->validate(9, new Range(min: 1, max: 5));
        $out = ValidationErrorSerializer::standalone()->serialize((new ValidationErrorBag(new ViolationKeyMap()))->fromViolations($violations));

        self::assertSame('This value should be between 1 and 5.', $out['_']['message']);
        self::assertSame('1', $out['_']['params']['min']);
        self::assertSame('5', $out['_']['params']['max']);
    }

    #[Test]
    public function aCustomMessageNeverRendersAPrivatePlaceholder(): void
    {
        $file = new ConstraintViolation('Bad /tmp/phpAbC123', 'Bad {{ file }}', ['{{ file }}' => '/tmp/phpAbC123'], null, 'doc', null);
        $value = new ConstraintViolation('Bad hunter2-posted', 'Bad {{ value }}', ['{{ value }}' => 'hunter2-posted'], null, 'name', 'hunter2-posted');
        $errors = (new ValidationErrorBag(new ViolationKeyMap()))->fromViolations(new ConstraintViolationList([$file, $value]));
        $serializer = ValidationErrorSerializer::standalone();

        foreach ([(string) json_encode($serializer->serialize($errors)), (string) json_encode($serializer->formErrors($errors))] as $json) {
            self::assertStringNotContainsString('phpAbC123', $json);
            self::assertStringNotContainsString('hunter2-posted', $json);
        }
    }

    #[Test]
    public function theUploadTempPathIsNeverOnTheWire(): void
    {
        $violation = new ConstraintViolation('The file is too large.', 'The file is too large.', ['{{ file }}' => '"/tmp/phpAb12Cd"', '{{ name }}' => '"a.pdf"', '{{ limit }}' => '1'], null, 'avatar', null, null, null, new Length(max: 1));
        $errors = (new ValidationErrorBag(new ViolationKeyMap()))->fromViolations(new ConstraintViolationList([$violation]));
        $serializer = ValidationErrorSerializer::standalone();

        $out = $serializer->serialize($errors);

        self::assertArrayNotHasKey('file', $out['avatar']['params']);
        self::assertSame('1', $out['avatar']['params']['limit']);
        self::assertStringNotContainsString('phpAb12Cd', (string) json_encode($out));
        self::assertStringNotContainsString('phpAb12Cd', (string) json_encode($serializer->formErrors($errors)));
    }

    #[Test]
    public function resolvesMessageThroughABoundTranslator(): void
    {
        $translator = new class implements TranslatorInterface, TranslationProbeInterface {
            public function trans(?string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                return 'TRANSLATED:' . ($domain ?? '');
            }

            public function getLocale(): string
            {
                return 'en';
            }

            public function has(string $id, ?string $domain = null, ?string $locale = null): bool
            {
                return true;
            }
        };

        $out = (new ValidationErrorSerializer($translator))->serialize([
            'agent_id' => new MessageWithDefault('validation.type', 'validators', ['type' => 'numeric'], 'fallback'),
        ]);

        self::assertSame('TRANSLATED:validators', $out['agent_id']['message']);
    }

    #[Test]
    public function fallsBackToDefaultMessageWhenTheTranslatorEchoesTheKey(): void
    {
        $translator = new class implements TranslatorInterface, TranslationProbeInterface {
            public function trans(?string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                return (string) $id;
            }

            public function getLocale(): string
            {
                return 'en';
            }

            public function has(string $id, ?string $domain = null, ?string $locale = null): bool
            {
                return true;
            }
        };

        $serializer = new ValidationErrorSerializer($translator);

        $out = $serializer->serialize([
            'agent_id' => new MessageWithDefault('validation.type', 'validators', ['type' => 'numeric'], 'This value should be of type numeric.'),
            'name' => new MessageWithDefault('validation.blank', 'validators'),
        ]);

        self::assertSame('This value should be of type numeric.', $out['agent_id']['message']);
        self::assertSame('validation.blank', $out['name']['message']);
    }

    #[Test]
    public function passesRawStringsThroughAndSerialisesLists(): void
    {
        $serializer = ValidationErrorSerializer::standalone();

        $out = $serializer->serialize([
            'note' => 'a literal string',
            'title' => [
                new MessageWithDefault('validation.not_blank', 'validators', [], 'This value should not be blank.'),
                new MessageWithDefault('validation.length.too_short', 'validators', ['limit' => 3], 'Too short.'),
            ],
        ]);

        self::assertSame('a literal string', $out['note']);
        self::assertCount(2, $out['title']);
        self::assertSame('validation.not_blank', $out['title'][0]['key']);
        self::assertSame('validation.length.too_short', $out['title'][1]['key']);
    }

    #[Test]
    public function omitsEmptyParams(): void
    {
        $out = ValidationErrorSerializer::standalone()->serialize([
            'title' => new MessageWithDefault('validation.not_blank', 'validators', [], 'This value should not be blank.'),
        ]);

        self::assertSame([
            'title' => [
                'message' => 'This value should not be blank.',
                'key' => 'validation.not_blank',
                'domain' => 'validators',
            ],
        ], $out);
    }

    #[Test]
    public function formErrorsKeepsTheStructuredMessages(): void
    {
        $errors = ValidationErrorSerializer::standalone()->formErrors([
            'note' => 'a literal string',
            'title' => new MessageWithDefault('validation.not_blank', 'validators', [], 'This value should not be blank.'),
            'tags' => [
                'Too many tags',
                new MessageWithDefault('validation.unique', 'validators', ['limit' => 3], 'Tags must be unique.'),
            ],
        ]);

        self::assertInstanceOf(FormErrors::class, $errors);
        self::assertSame('a literal string', $errors->errors['note']);
        self::assertEquals(
            new FieldMessage('This value should not be blank.', 'validation.not_blank', 'validators'),
            $errors->errors['title'],
        );
        self::assertSame(
            '{"note":"a literal string",'
            . '"title":{"message":"This value should not be blank.","key":"validation.not_blank","domain":"validators"},'
            . '"tags":["Too many tags",{"message":"Tags must be unique.","key":"validation.unique","domain":"validators","params":{"limit":3}}]}',
            json_encode($errors, JSON_THROW_ON_ERROR),
        );
    }

    #[Test]
    public function formErrorsAndTheSerializedBodyAgreeOnEachMessage(): void
    {
        $map = ['title' => new MessageWithDefault('validation.length.too_short', 'validators', ['limit' => 3], 'Too short.')];
        $serializer = ValidationErrorSerializer::standalone();

        self::assertSame(
            json_encode($serializer->serialize($map), JSON_THROW_ON_ERROR),
            json_encode($serializer->formErrors($map), JSON_THROW_ON_ERROR),
        );
    }

    #[Test]
    public function rejectsListParamsInTheBody(): void
    {
        // params are keyed by placeholder name; a list cannot encode as the
        // JSON object FieldMessage requires.
        $this->expectException(InvalidArgumentException::class);

        ValidationErrorSerializer::standalone()->serialize([
            'title' => new MessageWithDefault('validation.custom', 'validators', ['x'], 'Bad.'),
        ]);
    }

    #[Test]
    public function rejectsListParamsInTheFlashedErrors(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ValidationErrorSerializer::standalone()->formErrors([
            'title' => [new MessageWithDefault('validation.custom', 'validators', ['x'], 'Bad.')],
        ]);
    }
}
