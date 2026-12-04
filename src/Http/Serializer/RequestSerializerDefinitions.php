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

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\NameConverter\CamelCaseToSnakeCaseNameConverter;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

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
 *   gets 415. A product adds `XmlEncoder` by decorating the service.
 * - `validator` uses the attribute mapping. It is registered only when the
 *   container has no `validator` yet.
 *
 * The serializer that renders Inertia props is another service: it keeps the
 * property names and has no encoder.
 *
 * @internal
 */
final class RequestSerializerDefinitions
{
    /** The id of the request serializer service. */
    public const string SERIALIZER_ID = 'middag.request_serializer';

    /** The id of the validator service. */
    public const string VALIDATOR_ID = 'validator';

    public static function register(ContainerBuilder $container): void
    {
        $container->register(self::SERIALIZER_ID, Serializer::class)
            ->setFactory([self::class, 'createSerializer']);

        if (!$container->has(self::VALIDATOR_ID)) {
            $container->register(self::VALIDATOR_ID, ValidatorInterface::class)
                ->setFactory([self::class, 'createValidator']);
        }
    }

    /**
     * The service factory of `middag.request_serializer`.
     */
    public static function createSerializer(): Serializer
    {
        return SerializerFactory::create(new CamelCaseToSnakeCaseNameConverter(), [new JsonEncoder()]);
    }

    /**
     * The service factory of `validator`.
     */
    public static function createValidator(): ValidatorInterface
    {
        return Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
    }
}
