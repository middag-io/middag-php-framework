<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel;

use Middag\Framework\Form\FormValidator;
use Middag\Framework\Http\ArgumentResolver\FormRequestValueResolver;
use Middag\Framework\Http\Request\AbstractFormRequest;
use Middag\Framework\Kernel\FrameworkDefaults;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * FW-019: the form engine, the form requests and the DTO mapping share the one
 * container validator.
 *
 * @internal
 */
#[CoversClass(FrameworkDefaults::class)]
#[CoversClass(FormRequestValueResolver::class)]
final class SingleValidatorWiringTest extends TestCase
{
    #[Test]
    public function theFormValidatorTakesTheContainerValidator(): void
    {
        $container = new ContainerBuilder();
        FrameworkDefaults::register($container);

        $arguments = $container->getDefinition(FormValidator::class)->getArguments();

        self::assertInstanceOf(Reference::class, $arguments[1]);
        self::assertSame(ValidatorInterface::class, (string) $arguments[1]);
    }

    #[Test]
    public function aFormRequestUsesTheValidatorGivenByTheResolver(): void
    {
        $validator = $this->createMock(ValidatorInterface::class);
        $formRequest = new class extends AbstractFormRequest {
            public function rules(): array
            {
                return ['name' => new Assert\NotBlank()];
            }
        };

        $resolver = new FormRequestValueResolver(
            new ServiceLocator([$formRequest::class => static fn (): AbstractFormRequest => $formRequest]),
            new ViolationKeyMap(),
            $validator,
        );
        $violations = new ConstraintViolationList();
        $validator->expects(self::once())->method('validate')->willReturn($violations);

        $argument = new ArgumentMetadata('r', $formRequest::class, false, false, null);
        $resolver->resolve(Request::create('/', 'POST', ['name' => 'x']), $argument);

        self::assertSame($validator, (new ReflectionProperty(AbstractFormRequest::class, 'validator'))->getValue($formRequest));
    }
}
