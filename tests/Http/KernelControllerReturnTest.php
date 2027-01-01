<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http;

use Composer\InstalledVersions;
use JsonSerializable;
use LogicException;
use Middag\Framework\Http\EventListener\ControllerResultListener;
use Middag\Framework\Http\Routing\RouteMiddlewareStack;
use Middag\Framework\Tests\Http\Fixture\OuterMiddleware;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * The result of a controller: a Response is the response; an array, a
 * JsonSerializable or another object becomes JSON (the framework's `kernel.view`
 * listener); null and a scalar are left to Symfony's HttpKernel, which answers
 * with its `ControllerDoesNotReturnResponseException`, a LogicException, and
 * Symfony's own message.
 *
 * @internal
 */
#[CoversClass(ControllerResultListener::class)]
final class KernelControllerReturnTest extends TestCase
{
    #[Test]
    public function anArrayBecomesJson(): void
    {
        $response = $this->call('array');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('{"id":7}', (string) $response->getBody());
    }

    #[Test]
    public function aJsonSerializableBecomesJson(): void
    {
        $response = $this->call('serializable');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"kind":"serialized"}', (string) $response->getBody());
    }

    #[Test]
    public function anObjectBecomesJsonThroughItsPublicProperties(): void
    {
        $response = $this->call('plainObject');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"name":"Ada"}', (string) $response->getBody());
    }

    #[Test]
    public function aResponseIsTheResponse(): void
    {
        $response = $this->call('response');

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('created', (string) $response->getBody());
    }

    #[Test]
    public function aPsrResponseIsTheResponse(): void
    {
        $response = $this->call('psrResponse');

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('no such person', (string) $response->getBody());
        self::assertStringStartsWith('text/plain', $response->getHeaderLine('Content-Type'));
        self::assertStringStartsWith('seen=1', $response->getHeaderLine('Set-Cookie'));
    }

    #[Test]
    public function aForgottenReturnIsALogicExceptionNotAnEmptyObject(): void
    {
        $body = $this->debugBody($this->call('nothing', true));

        self::assertTrue(is_a((string) ($body['debug']['exception'] ?? ''), LogicException::class, true), 'a LogicException');
        self::assertStringContainsString('it returned null', (string) ($body['debug']['message'] ?? ''));
        self::assertStringContainsString('Did you forget to add a return statement', (string) ($body['debug']['message'] ?? ''));
    }

    /**
     * A `void` action is Symfony's call: 8.2 and later answer 204 for it,
     * 7.4 and 8.1 treat it as a forgotten return. The framework adds nothing
     * on top.
     */
    #[Test]
    public function aVoidActionFollowsSymfony(): void
    {
        $response = $this->call('declaredVoid', true);

        if (version_compare((string) InstalledVersions::getVersion('symfony/http-kernel'), '8.2.0', '>=')) {
            self::assertSame(204, $response->getStatusCode());

            return;
        }

        $body = $this->debugBody($response);
        self::assertStringContainsString('it returned null', (string) ($body['debug']['message'] ?? ''));
    }

    #[Test]
    #[DataProvider('scalarActions')]
    public function aScalarIsALogicException(string $action, string $type): void
    {
        $body = $this->debugBody($this->call($action, true));

        self::assertTrue(is_a((string) ($body['debug']['exception'] ?? ''), LogicException::class, true), 'a LogicException');
        self::assertStringContainsString('it returned ' . $type, (string) ($body['debug']['message'] ?? ''));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function scalarActions(): iterable
    {
        yield 'string' => ['text', 'a string ("hello")'];

        yield 'int' => ['number', 'a number (42)'];

        yield 'float' => ['decimal', 'a number (1.5)'];

        yield 'bool' => ['flag', 'a boolean value (true)'];
    }

    #[Test]
    public function aScalarIsAServerErrorWithoutDebug(): void
    {
        $response = $this->call('text');

        self::assertSame(500, $response->getStatusCode());
        self::assertStringNotContainsString('hello', (string) $response->getBody());
    }

    #[Test]
    public function anActionBehindRouteMiddlewareFollowsTheSameRules(): void
    {
        $routes = new RouteCollection();
        $routes->add('array', new Route('/array', [
            '_controller' => [KernelControllerReturnProbe::class, 'array'],
            RouteMiddlewareStack::MIDDLEWARE_DEFAULT => [OuterMiddleware::class],
        ]));
        $routes->add('nothing', new Route('/nothing', [
            '_controller' => [KernelControllerReturnProbe::class, 'nothing'],
            RouteMiddlewareStack::MIDDLEWARE_DEFAULT => [OuterMiddleware::class],
        ]));

        $array = $this->kernel($routes, false)->handle($this->request('/array'));

        self::assertSame(200, $array->getStatusCode());
        self::assertSame('{"id":7}', (string) $array->getBody());
        self::assertSame('outer', $array->getHeaderLine('X-Chain'));

        $body = $this->debugBody($this->kernel($routes, true)->handle($this->request('/nothing')));

        self::assertTrue(is_a((string) ($body['debug']['exception'] ?? ''), LogicException::class, true), 'a LogicException');
    }

    #[Test]
    public function aRouteClosureFollowsTheSameRulesWithAndWithoutMiddleware(): void
    {
        $routes = new RouteCollection();
        $routes->add('data', new Route('/data', ['_controller' => static fn (): array => ['ok' => true]]));
        $routes->add('text', new Route('/text', ['_controller' => static fn (): string => 'hello']));
        $routes->add('guarded', new Route('/guarded', [
            '_controller' => static fn (): ?array => null,
            RouteMiddlewareStack::MIDDLEWARE_DEFAULT => [OuterMiddleware::class],
        ]));

        $data = $this->kernel($routes, false)->handle($this->request('/data'));

        self::assertSame('{"ok":true}', (string) $data->getBody());

        $text = $this->debugBody($this->kernel($routes, true)->handle($this->request('/text')));

        self::assertTrue(is_a((string) ($text['debug']['exception'] ?? ''), LogicException::class, true), 'a LogicException');

        $guarded = $this->debugBody($this->kernel($routes, true)->handle($this->request('/guarded')));

        self::assertTrue(is_a((string) ($guarded['debug']['exception'] ?? ''), LogicException::class, true), 'a LogicException');
        self::assertStringContainsString('it returned null', (string) ($guarded['debug']['message'] ?? ''));
    }

    /**
     * @return array<string, mixed>
     */
    private function debugBody(ResponseInterface $response): array
    {
        self::assertSame(500, $response->getStatusCode());

        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }

    private function call(string $action, bool $debug = false): ResponseInterface
    {
        $routes = new RouteCollection();
        $routes->add($action, new Route('/' . $action, ['_controller' => [KernelControllerReturnProbe::class, $action]]));

        return $this->kernel($routes, $debug)->handle($this->request('/' . $action));
    }

    private function request(string $path): ServerRequest
    {
        return (new ServerRequest('GET', $path))->withHeader('Accept', 'application/json');
    }

    private function kernel(RouteCollection $routes, bool $debug): KernelHarness
    {
        $harness = KernelHarness::create()->debug($debug)->controller(KernelControllerReturnProbe::class);

        foreach ($routes->all() as $name => $route) {
            $harness->withRoute($name, $route);
        }

        return $harness->build(static function (ContainerBuilder $container): void {
            // Route middleware are services found through the locator of this tag.
            $container->register(OuterMiddleware::class, OuterMiddleware::class)
                ->addTag('middag.route_middleware');
        });
    }
}

/**
 * @internal
 */
final class KernelControllerReturnProbe
{
    /**
     * @return array<string, int>
     */
    public function array(): array
    {
        return ['id' => 7];
    }

    public function serializable(): JsonSerializable
    {
        return new class implements JsonSerializable {
            public function jsonSerialize(): array
            {
                return ['kind' => 'serialized'];
            }
        };
    }

    public function plainObject(): KernelControllerReturnRecord
    {
        return new KernelControllerReturnRecord('Ada');
    }

    public function psrResponse(): ResponseInterface
    {
        return new \Nyholm\Psr7\Response(404, ['Content-Type' => 'text/plain', 'Set-Cookie' => 'seen=1; Path=/'], 'no such person');
    }

    public function response(): Response
    {
        return new Response('created', 201);
    }

    /**
     * Declares no return type on purpose: Symfony 8.x answers a 204 for an
     * action declared `void`, so only an undeclared return is a forgotten one
     * on both supported lines.
     */
    public function nothing(): null
    {
        return null;
    }

    public function declaredVoid(): void {}

    public function text(): string
    {
        return 'hello';
    }

    public function number(): int
    {
        return 42;
    }

    public function decimal(): float
    {
        return 1.5;
    }

    public function flag(): bool
    {
        return true;
    }
}

/**
 * @internal
 */
final readonly class KernelControllerReturnRecord
{
    public function __construct(public string $name) {}
}
