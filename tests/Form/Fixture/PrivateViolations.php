<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Form\Fixture;

use LogicException;
use ReflectionClass;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Real violations that carry another field's posted value or the client's file
 * name, for the privacy tests of every engine.
 *
 * @internal
 */
final class PrivateViolations
{
    public const string SECRET = 'hunter2-posted';

    public const string FILE_SECRET = 'sekrit-token-9f3a';

    /**
     * A `GreaterThan(propertyPath: 'other')` violation.
     */
    public static function comparison(?TranslatorInterface $translator = null): ConstraintViolationInterface
    {
        $form = new class {
            public int $other = 50;

            #[Assert\GreaterThan(propertyPath: 'other')]
            public int $amount = 3;
        };

        return self::first(self::validator($translator)->validate($form));
    }

    /**
     * An `AtLeastOneOf` violation whose nested messages hold the posted secret.
     */
    public static function atLeastOneOf(): ConstraintViolationInterface
    {
        $form = new class {
            public string $password = PrivateViolations::SECRET;

            #[Assert\AtLeastOneOf([new Assert\EqualTo(propertyPath: 'password'), new Assert\Length(min: 50)])]
            public string $confirm = 'other';
        };

        return self::first(self::validator()->validate($form));
    }

    /**
     * A violation of a Bic whose IBAN is read from another property.
     */
    public static function bicAgainstAnotherField(): ConstraintViolationInterface
    {
        // The constraint needs the Intl component to be built normally.
        $bic = (new ReflectionClass(Assert\Bic::class))->newInstanceWithoutConstructor();
        $bic->ibanPropertyPath = 'iban';

        return new ConstraintViolation(
            'This Business Identifier Code (BIC) is not associated with IBAN DE89370400440532013000.',
            'This Business Identifier Code (BIC) is not associated with IBAN {{ iban }}.',
            ['{{ value }}' => '"BOFAUS3N"', '{{ iban }}' => 'DE89370400440532013000'],
            null,
            'bic',
            'BOFAUS3N',
            null,
            Assert\Bic::INVALID_IBAN_COUNTRY_CODE_ERROR,
            $bic,
        );
    }

    /**
     * A File violation whose message and params hold the client's file name.
     */
    public static function fileWithClientName(): ConstraintViolationInterface
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($path, 'x');
        $upload = new UploadedFile($path, self::FILE_SECRET . '.' . self::FILE_SECRET, null, null, true);

        return self::first(Validation::createValidator()->validate($upload, new Assert\File(extensions: ['png'])));
    }

    /**
     * A Yaml violation: Symfony puts the parser error, which quotes the posted
     * text, in `{{ error }}`.
     */
    public static function yamlError(): ConstraintViolationInterface
    {
        // Built by hand: the constraint needs symfony/yaml to be constructed.
        $yaml = (new ReflectionClass(Assert\Yaml::class))->newInstanceWithoutConstructor();
        $error = 'Malformed inline YAML string at line 1 (near "a: [' . self::SECRET . '").';

        return new ConstraintViolation(
            'This value is not valid YAML: ' . $error,
            'This value is not valid YAML: {{ error }}',
            ['{{ error }}' => $error, '{{ line }}' => 1],
            null,
            'config',
            'a: [' . self::SECRET,
            null,
            Assert\Yaml::INVALID_YAML_ERROR,
            $yaml,
        );
    }

    /**
     * An ExpressionSyntax violation: Symfony puts the syntax error, which
     * quotes the posted expression, in `{{ syntax_error }}`.
     */
    public static function expressionSyntaxError(): ConstraintViolationInterface
    {
        return self::first(Validation::createValidator()->validate(
            'a + ' . self::SECRET . ' $$',
            new Assert\ExpressionSyntax(message: 'This value should be a valid expression: {{ syntax_error }}'),
        ));
    }

    /**
     * A violation of a constraint that is not a File, whose own `{{ name }}`
     * and `{{ extension }}` are no client file name.
     */
    public static function nameOfAnotherConstraint(): ConstraintViolationInterface
    {
        return new ConstraintViolation(
            'The section title is required (core).',
            'The section {{ name }} is required ({{ extension }}).',
            ['{{ name }}' => 'title', '{{ extension }}' => 'core'],
            null,
            'title',
            '',
            null,
            Assert\NotBlank::IS_BLANK_ERROR,
            new Assert\NotBlank(),
        );
    }

    private static function validator(?TranslatorInterface $translator = null): ValidatorInterface
    {
        $builder = Validation::createValidatorBuilder()->enableAttributeMapping();

        if ($translator instanceof TranslatorInterface) {
            $builder->setTranslator($translator)->setTranslationDomain('validators');
        }

        return $builder->getValidator();
    }

    private static function first(iterable $violations): ConstraintViolationInterface
    {
        foreach ($violations as $violation) {
            return $violation;
        }

        throw new LogicException('The fixture produced no violation.');
    }
}
