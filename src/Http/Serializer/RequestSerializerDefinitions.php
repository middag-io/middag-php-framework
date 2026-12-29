<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Serializer;

use Middag\Framework\Http\Validation\ContainerConstraintValidatorFactory;
use Middag\Framework\Http\Validation\MappedInputValidator;
use Middag\Framework\Shared\Contract\InputTimeZoneProviderInterface;
use Middag\Framework\Translation\StandaloneTranslator;
use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\NameConverter\CamelCaseToSnakeCaseNameConverter;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Validator\ConstraintValidatorInterface;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Registers the two services that the request payload resolver reads: the
 * request serializer and the validator.
 *
 * - `middag.request_serializer` has the Symfony normalizers, a name converter
 *   that reads `#[SerializedName]` first and then converts camelCase to
 *   snake_case (so `fullName` is `full_name` on the wire), the attribute
 *   metadata (`#[Context]`, `#[SerializedName]`) and a `JsonEncoder`. The
 *   encoder is required: a JSON body is decoded by `deserialize()`, which a
 *   serializer with no encoder refuses. XML is not supported, so an XML body
 *   gets 415. A component adds `XmlEncoder` by decorating the service.
 * - `validator` (also `ValidatorInterface`) uses the attribute mapping and a
 *   {@see ContainerConstraintValidatorFactory}. It is registered only when the
 *   container has no `validator` yet; a host replaces it by binding either id.
 *
 * The serializer that renders Inertia props is another service: it keeps the
 * property names and has no encoder.
 *
 * The class is `@internal`, but the id `middag.request_serializer` is part of
 * the public surface (API-STABILITY.md, Request input and forms): a host
 * adapter injects the service by that id.
 *
 * @internal
 */
final class RequestSerializerDefinitions
{
    /** The id of the request serializer service; the id string is `@api`. */
    public const string SERIALIZER_ID = 'middag.request_serializer';

    /** The id of the validator service. */
    public const string VALIDATOR_ID = 'validator';

    /** The id of the validator of a mapped input: the one above, with a limit for each text and list that says none. */
    public const string MAPPED_INPUT_VALIDATOR_ID = 'middag.mapped_input_validator';

    /** The tag of a constraint validator that is a service. */
    public const string VALIDATOR_TAG = 'validator.constraint_validator';

    public static function register(ContainerBuilder $container): void
    {
        $container->register(self::SERIALIZER_ID, Serializer::class)
            ->setFactory([self::class, 'createSerializer'])
            ->setArguments([new Reference(InputTimeZoneProviderInterface::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE)]);

        self::registerValidator($container);
    }

    /**
     * Bind the `validator` service (and the `ValidatorInterface` alias) unless
     * the container has them. The form engine, the form requests and the DTO
     * mapping all take this one validator, so a violation reads the same
     * translated message everywhere. It uses the bound
     * `TranslatorInterface`, domain `validators`, when there is one.
     */
    public static function registerValidator(ContainerBuilder $container): void
    {
        // The validator-as-a-service contract: a host that bound its own
        // validator, by the `validator` id or by the interface, keeps it.
        if (!$container->has(self::VALIDATOR_ID)) {
            if ($container->has(ValidatorInterface::class)) {
                $container->setAlias(self::VALIDATOR_ID, ValidatorInterface::class);
            } else {
                $container->register(self::VALIDATOR_ID, ValidatorInterface::class)
                    ->setFactory([self::class, 'createValidator'])
                    ->setArguments([
                        new ServiceLocatorArgument(new TaggedIteratorArgument(self::VALIDATOR_TAG, 'key', needsIndexes: true)),
                        new Reference(TranslatorInterface::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
                    ]);
            }
        }

        if (!$container->has(ValidatorInterface::class)) {
            $container->setAlias(ValidatorInterface::class, self::VALIDATOR_ID);
        }

        $container->register(self::MAPPED_INPUT_VALIDATOR_ID, MappedInputValidator::class)
            ->setArguments([new Reference(self::VALIDATOR_ID)]);

        $container->registerForAutoconfiguration(ConstraintValidatorInterface::class)
            ->addTag(self::VALIDATOR_TAG);
    }

    /**
     * The service factory of `middag.request_serializer`. A calendar date of a
     * DTO becomes 00:00 in the bound {@see InputTimeZoneProviderInterface}, UTC
     * without one.
     */
    public static function createSerializer(?InputTimeZoneProviderInterface $inputTimeZone = null): Serializer
    {
        return SerializerFactory::create(new CamelCaseToSnakeCaseNameConverter(), [new JsonEncoder()], [], $inputTimeZone);
    }

    /**
     * The service factory of `validator`: attribute mapping, and constraint
     * validators taken from `$validatorLocator` (the tagged services) before
     * they are instantiated.
     */
    public static function createValidator(?ContainerInterface $validatorLocator = null, ?TranslatorInterface $translator = null): ValidatorInterface
    {
        $builder = Validation::createValidatorBuilder()
            ->enableAttributeMapping()
            ->setConstraintValidatorFactory(new ContainerConstraintValidatorFactory($validatorLocator ?? new ServiceLocator([])));

        if ($translator instanceof TranslatorInterface) {
            $builder->setTranslator($translator)->setTranslationDomain(StandaloneTranslator::VALIDATORS_DOMAIN);
        }

        return $builder->getValidator();
    }
}
