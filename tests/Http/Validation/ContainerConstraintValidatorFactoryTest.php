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

use Middag\Framework\Http\Validation\ContainerConstraintValidatorFactory;
use Middag\Framework\Tests\Http\Validation\Fixture\NeedsGreeting;
use Middag\Framework\Tests\Http\Validation\Fixture\NeedsGreetingValidator;
use Middag\Framework\Tests\Http\Validation\Fixture\Plain;
use Middag\Framework\Tests\Http\Validation\Fixture\PlainValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotBlankValidator;
use Symfony\Component\Validator\Exception\ValidatorException;

/**
 * @internal
 */
#[CoversClass(ContainerConstraintValidatorFactory::class)]
final class ContainerConstraintValidatorFactoryTest extends TestCase
{
    #[Test]
    public function aValidatorThatIsAServiceIsTakenFromTheLocatorAndShared(): void
    {
        $service = new NeedsGreetingValidator('hello');
        $factory = new ContainerConstraintValidatorFactory(new ServiceLocator([NeedsGreetingValidator::class => static fn (): NeedsGreetingValidator => $service]));

        self::assertSame($service, $factory->getInstance(new NeedsGreeting()));
        self::assertSame($service, $factory->getInstance(new NeedsGreeting()));
    }

    #[Test]
    public function aValidatorThatIsNotAServiceIsInstantiatedWithNoArguments(): void
    {
        $factory = new ContainerConstraintValidatorFactory(new ServiceLocator([]));

        self::assertInstanceOf(PlainValidator::class, $factory->getInstance(new Plain()));
        self::assertInstanceOf(NotBlankValidator::class, $factory->getInstance(new NotBlank()));
    }

    #[Test]
    public function aMissingValidatorClassIsAnExplicitError(): void
    {
        $constraint = new class extends NotBlank {
            public function validatedBy(): string
            {
                return 'No\Such\Validator';
            }
        };
        $factory = new ContainerConstraintValidatorFactory(new ServiceLocator([]));

        $this->expectException(ValidatorException::class);
        $this->expectExceptionMessage('No\Such\Validator');

        $factory->getInstance($constraint);
    }
}
