<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Resolver;

use Middag\Framework\Http\ArgumentResolver\FormValueResolver;
use Middag\Ui\Form\Contract\FormInterface;
use Middag\Ui\Form\FormState;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadataFactory;

/**
 * The form argument: a form class is claimed, an argument of any other type is
 * left to the next value resolver, and an unsafe method hydrates and validates.
 *
 * @internal
 */
#[CoversClass(FormValueResolver::class)]
final class FormResolverTest extends TestCase
{
    #[Test]
    public function supportsReturnsTrueForFormInterfaceSubclass(): void
    {
        $resolver = new FormValueResolver($this->locator(new FakeForm()));

        $this->assertNotSame([], $resolver->resolve(Request::create('/foo'), $this->argument('form')));
    }

    #[Test]
    public function supportsReturnsFalseForNonFormType(): void
    {
        $resolver = new FormValueResolver($this->locator(new FakeForm()));

        $this->assertSame([], $resolver->resolve(Request::create('/foo'), $this->argument('plain')));
    }

    #[Test]
    public function resolveOnGetReturnsFormWithoutHydrateOrValidate(): void
    {
        $form = new FakeForm();
        $resolver = new FormValueResolver($this->locator($form));

        $result = $resolver->resolve(Request::create('/foo', 'GET'), $this->argument('form'));

        $this->assertSame([$form], $result);
        $this->assertSame(0, $form->hydrateCalls);
        $this->assertSame(0, $form->validateCalls);
    }

    #[Test]
    public function resolveOnPostHydratesAndValidates(): void
    {
        $form = new FakeForm();
        $request = Request::create('/foo', 'POST', ['name' => 'invoice-1']);
        $resolver = new FormValueResolver($this->locator($form));

        $resolver->resolve($request, $this->argument('form'));

        $this->assertSame(['name' => 'invoice-1'], $form->lastInput);
        $this->assertSame(1, $form->hydrateCalls);
        $this->assertSame(1, $form->validateCalls);
        $this->assertTrue($form->isSubmittedAndValid());
    }

    #[Test]
    public function resolveOnDeleteHydratesAndValidates(): void
    {
        $form = new FakeForm();
        $request = Request::create('/foo', 'DELETE', ['id' => '5']);
        $resolver = new FormValueResolver($this->locator($form));

        $resolver->resolve($request, $this->argument('form'));

        $this->assertSame(['id' => '5'], $form->lastInput);
        $this->assertSame(1, $form->hydrateCalls);
        $this->assertSame(1, $form->validateCalls);
    }

    private function argument(string $name): ArgumentMetadata
    {
        foreach ((new ArgumentMetadataFactory())->createArgumentMetadata([new FakeFormController(), 'controllerMethod']) as $argument) {
            if ($argument->getName() === $name) {
                return $argument;
            }
        }

        throw new RuntimeException('parameter not found');
    }

    private function locator(FakeForm $form): ServiceLocator
    {
        return new ServiceLocator([FakeForm::class => static fn (): FakeForm => $form]);
    }
}

final class FakeForm implements FormInterface
{
    public int $hydrateCalls = 0;

    public int $validateCalls = 0;

    /** @var array<string, mixed> */
    public array $lastInput = [];

    public function schema(): array
    {
        return [];
    }

    public function hydrate(array $input): void
    {
        ++$this->hydrateCalls;
        $this->lastInput = $input;
    }

    public function validate(): void
    {
        ++$this->validateCalls;
    }

    public function isSubmittedAndValid(): bool
    {
        return $this->hydrateCalls > 0 && $this->validateCalls > 0;
    }

    public function validated(): array
    {
        return $this->lastInput;
    }

    public function errors(): array
    {
        return [];
    }

    public function state(): FormState
    {
        return new FormState();
    }
}

final class FakeFormController
{
    public function controllerMethod(FakeForm $form, string $plain = ''): void {}
}
