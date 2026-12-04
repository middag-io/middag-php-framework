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

use Middag\Framework\Tests\Http\ArgumentResolver\Support\ResolverHarness;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;

/**
 * Services reach a controller argument by type-hint through Symfony's
 * `ServiceValueResolver` on the controller's argument locator: builtin and
 * union types are never taken from the container, and a class the container
 * lacks is not invented.
 *
 * @internal
 */
#[CoversNothing]
final class ContainerResolverTest extends TestCase
{
    #[Test]
    public function aClassTypeThatTheContainerCanProvideIsInjected(): void
    {
        $harness = $this->harness(true);

        $arguments = $this->arguments($harness, ['count' => '3', 'union' => 'x']);

        $this->assertSame($harness->container->get(ContainerResolverService::class), $arguments[0]);
    }

    #[Test]
    public function aBuiltinTypeIsNeverTakenFromTheContainer(): void
    {
        $arguments = $this->arguments($this->harness(true), ['count' => '3', 'union' => 'x']);

        $this->assertSame(3, $arguments[1]);
    }

    #[Test]
    public function aUnionTypeIsNeverTakenFromTheContainer(): void
    {
        $arguments = $this->arguments($this->harness(true), ['count' => '3', 'union' => 'x']);

        $this->assertSame('x', $arguments[2]);
    }

    #[Test]
    public function aClassTheContainerLacksIsNotInvented(): void
    {
        $harness = $this->harness(false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('$svc');

        $this->arguments($harness, ['count' => '3', 'union' => 'x']);
    }

    private function harness(bool $withService): ResolverHarness
    {
        return ResolverHarness::build(static function (ContainerBuilder $container) use ($withService): void {
            if ($withService) {
                $container->register(ContainerResolverService::class, ContainerResolverService::class)->setPublic(true);
            }

            $container->register(ContainerResolverController::class, ContainerResolverController::class)->setAutoconfigured(true);
        });
    }

    /**
     * @param array<string, mixed> $route
     *
     * @return list<mixed>
     */
    private function arguments(ResolverHarness $harness, array $route): array
    {
        $request = new Request(attributes: ['_controller' => ContainerResolverController::class . '::action'] + $route);

        return $harness->argumentResolver()->getArguments($request, [new ContainerResolverController(), 'action']);
    }
}

final class ContainerResolverService {}

#[AsController]
final class ContainerResolverController
{
    public function action(ContainerResolverService $svc, int $count, int|string $union): void {}
}
