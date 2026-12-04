<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\ArgumentResolver;

use LogicException;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\Greeter;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\MethodRouteController;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\PayloadDto;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\ProbeController;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\UntaggedController;
use Middag\Framework\Tests\Http\ArgumentResolver\Support\ResolverHarness;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;

/**
 * Services reach an action through the controller argument locator: a tagged
 * controller gets them, and an untagged controller or a closure with a service
 * argument fails with an explicit error naming the class and the argument,
 * never `null` and never a generic 500.
 *
 * @internal
 */
#[CoversNothing]
final class ServiceArgumentRegistrationTest extends TestCase
{
    #[Test]
    public function aTaggedControllerGetsTheServiceInTheArgument(): void
    {
        $harness = $this->harness();

        $response = $harness->handle(new Request(), ProbeController::class . '::service', ['id' => '9']);

        self::assertSame('hello', $response->getContent());
        $probe = $harness->container->get(ProbeController::class);
        self::assertInstanceOf(ProbeController::class, $probe);
        self::assertInstanceOf(Greeter::class, $probe->received[0]);
        self::assertSame(9, $probe->received[1]);
    }

    #[Test]
    public function aControllerTaggedByTheAttributeAutoconfigurationGetsTheService(): void
    {
        $harness = ResolverHarness::build(static function (ContainerBuilder $container): void {
            $container->register(Greeter::class, Greeter::class);
            $container->register(ProbeController::class, ProbeController::class)->setAutoconfigured(true);
        });

        self::assertSame('hello', $harness->handle(new Request(), ProbeController::class . '::service', ['id' => '1'])->getContent());
    }

    #[Test]
    public function aControllerWithARouteOnlyOnAMethodIsTaggedByTheAutoconfiguration(): void
    {
        $harness = ResolverHarness::build(static function (ContainerBuilder $container): void {
            $container->register(Greeter::class, Greeter::class);
            $container->register(MethodRouteController::class, MethodRouteController::class)->setAutoconfigured(true);
        });

        self::assertSame('hello', $harness->handle(new Request(), MethodRouteController::class . '::greet')->getContent());
    }

    #[Test]
    public function anUntaggedControllerIsRefusedByTheResolverNamingTheClass(): void
    {
        $harness = $this->harness();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(UntaggedController::class);
        $this->expectExceptionMessage('controller.service_arguments');

        $harness->handle(new Request(), UntaggedController::class . '::action');
    }

    #[Test]
    public function anUntaggedControllerWithAServiceArgumentIsAnExplicitErrorNamingTheClassAndTheArgument(): void
    {
        $harness = $this->harness();
        $request = new Request(attributes: ['_controller' => UntaggedController::class . '::action']);

        try {
            $harness->argumentResolver()->getArguments($request, [new UntaggedController(), 'action']);
            self::fail('The argument cannot be resolved.');
        } catch (RuntimeException $runtimeException) {
            self::assertStringContainsString('$greeter', $runtimeException->getMessage());
            self::assertStringContainsString(UntaggedController::class . '::action()', $runtimeException->getMessage());
            self::assertStringContainsString('controller.service_arguments', $runtimeException->getMessage());
        }
    }

    #[Test]
    public function aClosureWithAServiceArgumentIsAnExplicitErrorNamingTheTypeAndTheArgument(): void
    {
        $harness = $this->harness();
        $closure = static fn (Greeter $greeter): Response => new Response($greeter->greet());

        try {
            $harness->handle(new Request(), $closure);
            self::fail('A closure cannot receive a service.');
        } catch (LogicException $logicException) {
            self::assertStringContainsString('$greeter', $logicException->getMessage());
            self::assertStringContainsString(Greeter::class, $logicException->getMessage());
            self::assertStringContainsString('closure', $logicException->getMessage());
            self::assertStringContainsString('controller', $logicException->getMessage());
        }
    }

    #[Test]
    public function aFirstClassCallableOfAControllerActionFollowsTheClosureRule(): void
    {
        $harness = $this->harness();
        $probe = new ProbeController();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('closure');

        $harness->handle(new Request(), $probe->service(...), ['id' => '1']);
    }

    #[Test]
    public function aClosureWithADefaultOrNullableClassArgumentIsLeftAlone(): void
    {
        $harness = $this->harness();
        $seen = [];
        $closure = static function (?Greeter $a, ?Greeter $b = null) use (&$seen): Response {
            $seen = [$a, $b];

            return new Response('ok');
        };

        $harness->handle(new Request(), $closure);

        self::assertSame([null, null], $seen);
    }

    #[Test]
    public function aClosureCanTakeTheRequestTheRouteValuesAndAMappedDto(): void
    {
        $harness = $this->harness();
        $seen = [];
        $closure = static function (
            Request $request,
            int $id,
            #[MapRequestPayload]
            PayloadDto $dto,
        ) use (&$seen): Response {
            $seen = [$request, $id, $dto];

            return new Response('ok');
        };
        $request = Request::create('/x', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"price":5,"full_name":"A B"}');

        $harness->handle($request, $closure, ['id' => '12']);

        self::assertSame($request, $seen[0]);
        self::assertSame(12, $seen[1]);
        self::assertEquals(new PayloadDto(5, 'A B'), $seen[2]);
    }

    private function harness(): ResolverHarness
    {
        return ResolverHarness::build(static function (ContainerBuilder $container): void {
            $container->register(Greeter::class, Greeter::class);
            $container->register(ProbeController::class, ProbeController::class)->addTag('controller.service_arguments');
            $container->register(UntaggedController::class, UntaggedController::class);
        });
    }
}
