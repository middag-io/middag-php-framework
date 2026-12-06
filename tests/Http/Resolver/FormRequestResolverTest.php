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

use Middag\Framework\Http\ArgumentResolver\FormRequestValueResolver;
use Middag\Framework\Http\Contract\FormRequestInterface;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Exception\NearMissValueResolverException;

/**
 * @internal
 */
#[CoversClass(FormRequestValueResolver::class)]
final class FormRequestResolverTest extends TestCase
{
    #[Test]
    public function supportsReturnsTrueForFormRequestSubclass(): void
    {
        $resolver = new FormRequestValueResolver(new ServiceLocator([FakeFormRequest::class => static fn (): FakeFormRequest => new FakeFormRequest()]), new ViolationKeyMap());

        // A resolver "supports" an argument by yielding a value for it.
        $this->assertCount(1, $resolver->resolve(Request::create('/'), $this->argument('request', FakeFormRequest::class)));
    }

    #[Test]
    public function supportsReturnsFalseForNonFormRequestType(): void
    {
        $resolver = new FormRequestValueResolver(new ServiceLocator([]), new ViolationKeyMap());

        $this->assertSame([], $resolver->resolve(Request::create('/'), $this->argument('plain', 'string')));
    }

    #[Test]
    public function resolveUsesContainerWhenBound(): void
    {
        $instance = new FakeFormRequest();
        $request = Request::create('/');
        $resolver = new FormRequestValueResolver(new ServiceLocator([FakeFormRequest::class => static fn (): FakeFormRequest => $instance]), new ViolationKeyMap());

        $result = $resolver->resolve($request, $this->argument('request', FakeFormRequest::class));

        $this->assertSame([$instance], $result);
        $this->assertSame($request, $instance->request);
        $this->assertSame(1, $instance->validateCalls);
    }

    #[Test]
    public function resolveDoesNotFallBackToNewWhenUnbound(): void
    {
        $resolver = new FormRequestValueResolver(new ServiceLocator([]), new ViolationKeyMap());

        $this->expectException(NearMissValueResolverException::class);
        $this->expectExceptionMessage(FakeFormRequest::class);

        $resolver->resolve(Request::create('/'), $this->argument('request', FakeFormRequest::class));
    }

    private function argument(string $name, string $type): ArgumentMetadata
    {
        return new ArgumentMetadata($name, $type, false, false, null);
    }
}

final class FakeFormRequest implements FormRequestInterface
{
    public int $validateCalls = 0;

    public ?Request $request = null;

    public function initialize(Request $request): void
    {
        $this->request = $request;
    }

    public function validate(): void
    {
        ++$this->validateCalls;
    }
}
