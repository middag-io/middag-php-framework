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

use Middag\Framework\Http\Serializer\RequestSerializerDefinitions;
use Middag\Framework\Tests\Http\Validation\Fixture\MappedDto;
use Middag\Framework\Tests\Http\Validation\Fixture\NeedsGreetingValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Middag\Framework\Tests\Fixture\Container\PublishForTestPass;

/**
 * @internal
 */
#[CoversClass(RequestSerializerDefinitions::class)]
final class ValidatorServiceTest extends TestCase
{
    #[Test]
    public function theValidatorIsInTheContainerWithAttributeMappingAndServiceValidators(): void
    {
        $container = new ContainerBuilder();
        RequestSerializerDefinitions::register($container);
        $container->register(NeedsGreetingValidator::class, NeedsGreetingValidator::class)
            ->setArguments(['hello'])
            ->addTag(RequestSerializerDefinitions::VALIDATOR_TAG);
        PublishForTestPass::publish($container, ValidatorInterface::class, 'validator');
        $container->compile();

        $validator = $container->get(ValidatorInterface::class);
        self::assertInstanceOf(ValidatorInterface::class, $validator);
        self::assertSame($validator, $container->get('validator'));

        $dto = new MappedDto();
        $dto->word = 'hi';

        $violations = $validator->validate($dto);

        self::assertCount(1, $violations);
        self::assertSame('expected hello', $violations[0]->getMessage());

        $dto->word = 'hello';
        self::assertCount(0, $validator->validate($dto));
    }

    #[Test]
    public function aValidatorServiceIsInjectedByTheAutoconfigurationOfTheInterface(): void
    {
        $container = new ContainerBuilder();
        RequestSerializerDefinitions::register($container);
        $container->register(NeedsGreetingValidator::class, NeedsGreetingValidator::class)
            ->setArguments(['hey'])
            ->setAutoconfigured(true);
        PublishForTestPass::publish($container, 'validator');
        $container->compile();

        $dto = new MappedDto();
        $dto->word = 'hey';

        self::assertCount(0, $container->get('validator')->validate($dto));
    }

    #[Test]
    public function constraintsWithoutAServiceStillValidate(): void
    {
        $container = new ContainerBuilder();
        RequestSerializerDefinitions::register($container);
        PublishForTestPass::publish($container, 'validator');
        $container->compile();

        self::assertCount(1, $container->get('validator')->validate('', new NotBlank()));
    }
}
