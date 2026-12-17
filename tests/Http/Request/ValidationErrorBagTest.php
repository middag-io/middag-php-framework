<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Request;

use Middag\Framework\Http\Validation\ValidationErrorBag;
use Middag\Framework\Tests\Form\Fixture\PrivateViolations;
use Middag\Framework\Translation\MessageWithDefault;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 */
#[CoversClass(ValidationErrorBag::class)]
final class ValidationErrorBagTest extends TestCase
{
    #[Test]
    public function buildsTranslatableMessagesKeyedBySnakeCaseField(): void
    {
        $violations = Validation::createValidator()->validate(
            ['agent_id' => 'x'],
            new Assert\Collection(['agent_id' => new Assert\Type('int')]),
        );

        $errors = (new ValidationErrorBag(new ViolationKeyMap()))->fromViolations($violations);

        self::assertArrayHasKey('agent_id', $errors);
        $message = $errors['agent_id'];
        self::assertInstanceOf(MessageWithDefault::class, $message);
        self::assertSame('validation.type', $message->key);
        self::assertSame('validators', $message->domain);
        self::assertArrayHasKey('type', $message->params);          // braces stripped from '{{ type }}'
        self::assertNotNull($message->defaultMessage);              // interpolated English fallback
    }

    #[Test]
    public function promotesAFieldToAListOnTheSecondError(): void
    {
        $bag = new ValidationErrorBag(new ViolationKeyMap());
        $errors = [];

        $bag->add($errors, 'title', new MessageWithDefault('validation.not_blank', 'validators'));
        $bag->add($errors, 'title', new MessageWithDefault('validation.length.too_short', 'validators'));

        self::assertIsArray($errors['title']);
        self::assertCount(2, $errors['title']);
    }

    #[Test]
    public function fieldNameStripsBracketsAndCamelCases(): void
    {
        $bag = new ValidationErrorBag(new ViolationKeyMap());

        self::assertSame('agent_id', $bag->fieldName('[agentId]'));
        self::assertSame('subject', $bag->fieldName('subject'));
        self::assertSame('_', $bag->fieldName(''));
    }

    #[Test]
    public function fieldNameKeepsIndexesOfPathsThatStartOrEndWithBrackets(): void
    {
        $bag = new ValidationErrorBag(new ViolationKeyMap());

        self::assertSame('tags.0', $bag->fieldName('[tags][0]'));
        self::assertSame('items.0', $bag->fieldName('items[0]'));
        self::assertSame('tags.0', $bag->fieldName('tags.0'));
        self::assertSame('items.0.street_name', $bag->fieldName('items[0].streetName'));
        self::assertSame('address.street_name', $bag->fieldName('[address][streetName]'));
        self::assertSame('_', $bag->fieldName(null));
    }

    #[Test]
    public function collectionAndAllViolationsReachTheClientUnderTheirIndexedKey(): void
    {
        $violations = Validation::createValidator()->validate(
            ['tags' => ['ok', '']],
            new Assert\Collection(['tags' => new Assert\All([new Assert\NotBlank()])]),
        );

        $errors = (new ValidationErrorBag(new ViolationKeyMap()))->fromViolations($violations);

        self::assertSame(['tags.1'], array_keys($errors));
    }

    #[Test]
    public function denormalizationMessageCarriesItsKeyAndEnglishFallback(): void
    {
        $message = (new ValidationErrorBag(new ViolationKeyMap()))->denormalizationMessage();

        self::assertSame('validation.invalid_type', $message->key);
        self::assertSame('This value is not valid.', $message->defaultMessage);
        self::assertSame([], $message->params);
    }

    #[Test]
    public function aDenormalizationErrorCarriesTheExpectedTypeWhenSymfonyKnowsIt(): void
    {
        $bag = new ValidationErrorBag(new ViolationKeyMap());

        // The shape Symfony's payload resolver builds for a type mismatch: no
        // constraint, no code, the type in the parameters.
        $violation = new ConstraintViolation(
            'This value should be of type int|string.',
            'This value should be of type {{ type }}.',
            ['{{ type }}' => 'int|string'],
            null,
            'customerId',
            null,
        );

        $message = $bag->messageFor($violation);

        self::assertSame('validation.invalid_type', $message->key);
        self::assertSame('validators', $message->domain);
        self::assertSame(['{{ type }}' => 'int|string'], $message->params);
        self::assertSame('This value should be of type int|string.', $message->defaultMessage);
    }

    #[Test]
    public function aDenormalizationErrorWithoutAKnownTypeKeepsTheGenericMessage(): void
    {
        $violation = new ConstraintViolation(
            'This value was of an unexpected type.',
            'This value was of an unexpected type.',
            [],
            null,
            'customerId',
            null,
        );

        $message = (new ValidationErrorBag(new ViolationKeyMap()))->messageFor($violation);

        self::assertSame('validation.invalid_type', $message->key);
        self::assertSame([], $message->params);
        self::assertSame('This value is not valid.', $message->defaultMessage);
    }

    #[Test]
    public function anotherFieldIsNamedRelativeToTheObjectThatHoldsTheViolatedProperty(): void
    {
        $bag = new ValidationErrorBag(new ViolationKeyMap());

        self::assertSame('password_confirmation', $bag->siblingFieldName('newPassword', 'passwordConfirmation'));
        self::assertSame('zip_again', $bag->siblingFieldName('address.zip', 'zipAgain'));
        self::assertSame('zip_again', $bag->siblingFieldName('items[0].zip', 'zipAgain'));
        self::assertSame('other.inner_value', $bag->siblingFieldName('a.b', 'other.innerValue'));
    }

    #[Test]
    public function anIbanPathIsTurnedIntoTheWireNameOfTheOtherField(): void
    {
        $violation = PrivateViolations::bicAgainstAnotherField();

        $message = (new ValidationErrorBag(new ViolationKeyMap()))->messageFor(
            $violation,
            static fn (string $path): string => 'bank_iban' . ($path === 'iban' ? '' : '_other'),
        );

        self::assertSame('bank_iban', $message->params['iban_path']);
        self::assertStringNotContainsString('DE89370400440532013000', (string) $message->defaultMessage, 'the other field value stays private');
        self::assertStringContainsString('bank_iban', (string) $message->defaultMessage);
        self::assertStringNotContainsString(' iban.', (string) $message->defaultMessage);
    }
}
