<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Validation;

use Generator;
use Middag\Framework\Form\Validation\ViolationMessages;
use Middag\Framework\Http\Validation\ValidationErrorBag;
use Middag\Framework\Http\ValidationErrorSerializer;
use Middag\Framework\Tests\Form\Fixture\PrivateViolations;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\ExpressionSyntax;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Yaml;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationInterface;

/**
 * The one privacy rule on the HTTP side: the 422 body and the flashed errors
 * carry no posted value, no other field's value and no client file name, and a
 * masked message keeps the locale of the bound translator.
 *
 * @internal
 */
#[CoversClass(ValidationErrorBag::class)]
#[CoversClass(ValidationErrorSerializer::class)]
final class ViolationPrivacyHttpTest extends TestCase
{
    #[Test]
    public function aMaskedComparisonMessageIsTranslatedInTheBodyAndTheFlash(): void
    {
        $translator = new Translator('pt_BR');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', ['This value should be greater than {{ compared_value }}.' => 'Este valor deve ser maior que {{ compared_value }}.'], 'pt_BR', 'validators');

        $violation = PrivateViolations::comparison($translator);
        $errors = ['amount' => (new ValidationErrorBag(new ViolationKeyMap(), translator: $translator))->messageFor($violation)];
        $serializer = new ValidationErrorSerializer($translator);

        self::assertSame('Este valor deve ser maior que other.', $serializer->serialize($errors)['amount']['message']);
        self::assertSame('Este valor deve ser maior que other.', json_decode(json_encode($serializer->formErrors($errors), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR)['amount']['message']);
    }

    #[Test]
    #[DataProvider('privateViolations')]
    public function noPrivateValueReachesTheBodyOrTheFlash(callable $violation, string $secret): void
    {
        /** @var ConstraintViolationInterface $violation */
        $violation = $violation();
        $errors = ['field' => (new ValidationErrorBag(new ViolationKeyMap()))->messageFor($violation)];
        $serializer = ValidationErrorSerializer::standalone();

        self::assertStringNotContainsString($secret, (string) json_encode($errors['field']->params));
        self::assertStringNotContainsString($secret, $errors['field']->defaultMessage ?? '');
        self::assertStringNotContainsString($secret, json_encode($serializer->serialize($errors), JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString($secret, json_encode($serializer->formErrors($errors), JSON_THROW_ON_ERROR));
    }

    /**
     * @return Generator<string, array{callable, string}>
     */
    public static function privateViolations(): Generator
    {
        yield 'at least one of' => [PrivateViolations::atLeastOneOf(...), PrivateViolations::SECRET];

        yield 'bic against another field' => [PrivateViolations::bicAgainstAnotherField(...), 'DE89370400440532013000'];

        yield 'client file name' => [PrivateViolations::fileWithClientName(...), PrivateViolations::FILE_SECRET];

        yield 'yaml parser error' => [PrivateViolations::yamlError(...), PrivateViolations::SECRET];

        yield 'expression syntax error' => [PrivateViolations::expressionSyntaxError(...), PrivateViolations::SECRET];
    }

    /**
     * `name` and `extension` are private only for a File (the client's file
     * name); another constraint keeps its own placeholders of that name.
     */
    #[Test]
    public function theFileNameMasksApplyToFileConstraintsOnly(): void
    {
        $message = (new ValidationErrorBag(new ViolationKeyMap()))->messageFor(PrivateViolations::nameOfAnotherConstraint());

        self::assertSame('The section title is required (core).', $message->defaultMessage);
        self::assertSame(['name' => 'title', 'extension' => 'core'], array_intersect_key($message->params, ['name' => 0, 'extension' => 0]));

        $errors = ['section' => $message];
        $serializer = ValidationErrorSerializer::standalone();
        $body = $serializer->serialize($errors)['section'];

        self::assertSame('The section title is required (core).', $body['message']);
        self::assertSame(['name' => 'title', 'extension' => 'core'], array_intersect_key($body['params'], ['name' => 0, 'extension' => 0]));

        $flash = json_decode(json_encode($serializer->formErrors($errors), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR)['section'];

        self::assertSame('The section title is required (core).', $flash['message']);
        self::assertSame(['name' => 'title', 'extension' => 'core'], array_intersect_key($flash['params'], ['name' => 0, 'extension' => 0]));
    }

    /**
     * An app translation may add a masked placeholder the source template does
     * not mention; the text is still rendered from the template, masked.
     */
    #[Test]
    #[DataProvider('constraintsWithAPrivatePlaceholder')]
    public function aTranslationThatAddsAMaskedPlaceholderDoesNotLeakIt(Constraint $constraint, string $param): void
    {
        $text = 'Custom: {{ error }} | {{ syntax_error }} | {{ value }}';
        $translator = new Translator('en');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', ['This value is not valid.' => $text], 'en', 'validators');

        $secret = PrivateViolations::SECRET;
        $violation = new ConstraintViolation(
            str_replace(['{{ error }}', '{{ syntax_error }}', '{{ value }}'], $secret, $text),
            'This value is not valid.',
            ['{{ ' . $param . ' }}' => $secret, '{{ value }}' => $secret],
            null,
            'field',
            $secret,
            null,
            'x',
            $constraint,
        );

        $errors = ['field' => (new ValidationErrorBag(new ViolationKeyMap(), translator: $translator))->messageFor($violation)];
        $serializer = new ValidationErrorSerializer($translator);

        self::assertStringNotContainsString($secret, $errors['field']->defaultMessage ?? '');
        self::assertStringNotContainsString($secret, json_encode($serializer->serialize($errors), JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString($secret, json_encode($serializer->formErrors($errors), JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString($secret, (new ViolationMessages(new ViolationKeyMap(), translator: $translator))->fieldMessage($violation)->message);
    }

    /**
     * @return Generator<string, array{Constraint, string}>
     */
    public static function constraintsWithAPrivatePlaceholder(): Generator
    {
        yield 'value' => [new NotBlank(), 'value'];

        yield 'yaml error' => [(new ReflectionClass(Yaml::class))->newInstanceWithoutConstructor(), 'error'];

        yield 'expression syntax error' => [new ExpressionSyntax(), 'syntax_error'];
    }

    #[Test]
    public function anAtLeastOneOfMessageIsTheOwnMessageOfTheConstraint(): void
    {
        $message = (new ValidationErrorBag(new ViolationKeyMap()))->messageFor(PrivateViolations::atLeastOneOf());

        self::assertSame('This value should satisfy at least one of the following constraints:', $message->defaultMessage);
    }

    #[Test]
    public function aBicAgainstAnotherFieldNamesTheField(): void
    {
        $message = (new ValidationErrorBag(new ViolationKeyMap()))->messageFor(PrivateViolations::bicAgainstAnotherField());

        self::assertSame('This Business Identifier Code (BIC) is not associated with IBAN iban.', $message->defaultMessage);
    }
}
