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

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\RequestValueResolver;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

/**
 * Injects the current Symfony Request (or a subclass) into controller methods,
 * ignoring builtins and unrelated objects: Symfony's `RequestValueResolver`,
 * the one the framework's argument resolution uses (no resolver of its own).
 *
 * @internal
 */
#[CoversClass(RequestValueResolver::class)]
final class RequestResolverTest extends TestCase
{
    #[Test]
    public function supportsAPlainRequestParameter(): void
    {
        $resolver = new RequestValueResolver();
        $request = Request::create('/');

        $this->assertSame([$request], $resolver->resolve($request, $this->argument('request', Request::class)));
    }

    #[Test]
    public function supportsARequestSubclassParameter(): void
    {
        $resolver = new RequestValueResolver();
        $request = Request::create('/');

        $this->assertSame([$request], $resolver->resolve($request, $this->argument('sub', RequestResolverSubRequest::class)));
    }

    #[Test]
    public function doesNotSupportABuiltinType(): void
    {
        $resolver = new RequestValueResolver();

        $this->assertSame([], $resolver->resolve(Request::create('/'), $this->argument('n', 'int')));
    }

    #[Test]
    public function doesNotSupportAnUnrelatedObjectType(): void
    {
        $resolver = new RequestValueResolver();

        $this->assertSame([], $resolver->resolve(Request::create('/'), $this->argument('other', RequestResolverOther::class)));
    }

    #[Test]
    public function resolveAlwaysReturnsTheInjectedRequest(): void
    {
        $request = Request::create('/orders');
        $resolver = new RequestValueResolver();

        $this->assertSame($request, $resolver->resolve($request, $this->argument('request', Request::class))[0]);
    }

    private function argument(string $name, string $type): ArgumentMetadata
    {
        return new ArgumentMetadata($name, $type, false, false, null);
    }
}

final class RequestResolverOther {}

final class RequestResolverSubRequest extends Request {}
