<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http;

use JsonSerializable;
use LogicException;
use Middag\Framework\Http\HttpKernel;
use Middag\Framework\Http\Routing\RouteMiddlewareStack;
use Middag\Framework\Tests\Http\Fixture\OuterMiddleware;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * The kernel's built-in view: a Response is the response; an array, a
 * JsonSerializable or another object becomes JSON; null and a scalar are a
 * LogicException, as Symfony's HttpKernel answers a controller whose return
 * value no `kernel.view` listener turned into a response.
 *
 * @internal
 */
#[CoversClass(HttpKernel::class)]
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
    public function aForgottenReturnIsALogicExceptionNotAnEmptyObject(): void
    {
        $body = $this->debugBody($this->call('nothing', true));

        self::assertSame(LogicException::class, $body['debug']['exception'] ?? null);
        self::assertStringContainsString('it returned null', (string) ($body['debug']['message'] ?? ''));
        self::assertStringContainsString('Did you forget to add a return statement', (string) ($body['debug']['message'] ?? ''));
    }

    #[Test]
    #[DataProvider('scalarActions')]
    public function aScalarIsALogicException(string $action, string $type): void
    {
        $body = $this->debugBody($this->call($action, true));

        self::assertSame(LogicException::class, $body['debug']['exception'] ?? null);
        self::assertStringContainsString('it returned ' . $type . '.', (string) ($body['debug']['message'] ?? ''));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function scalarActions(): iterable
    {
        yield 'string' => ['text', 'string'];

        yield 'int' => ['number', 'int'];

        yield 'float' => ['decimal', 'float'];

        yield 'bool' => ['flag', 'bool'];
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
            '_controller' => ['probe', 'array'],
            RouteMiddlewareStack::MIDDLEWARE_DEFAULT => [OuterMiddleware::class],
        ]));
        $routes->add('nothing', new Route('/nothing', [
            '_controller' => ['probe', 'nothing'],
            RouteMiddlewareStack::MIDDLEWARE_DEFAULT => [OuterMiddleware::class],
        ]));

        $array = $this->kernel($routes, false)->handle($this->request('/array'));

        self::assertSame(200, $array->getStatusCode());
        self::assertSame('{"id":7}', (string) $array->getBody());
        self::assertSame('outer', $array->getHeaderLine('X-Chain'));

        $body = $this->debugBody($this->kernel($routes, true)->handle($this->request('/nothing')));

        self::assertSame(LogicException::class, $body['debug']['exception'] ?? null);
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

        self::assertSame(LogicException::class, $text['debug']['exception'] ?? null);

        $guarded = $this->debugBody($this->kernel($routes, true)->handle($this->request('/guarded')));

        self::assertSame(LogicException::class, $guarded['debug']['exception'] ?? null);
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
        $routes->add($action, new Route('/' . $action, ['_controller' => ['probe', $action]]));

        return $this->kernel($routes, $debug)->handle($this->request('/' . $action));
    }

    private function request(string $path): ServerRequest
    {
        return (new ServerRequest('GET', $path))->withHeader('Accept', 'application/json');
    }

    private function kernel(RouteCollection $routes, bool $debug): HttpKernel
    {
        $psr17 = new Psr17Factory();

        return new HttpKernel(
            $this->container(),
            $routes,
            new RequestContext(),
            new HttpFoundationFactory(),
            new PsrHttpFactory($psr17, $psr17, $psr17, $psr17),
            $debug,
        );
    }

    private function container(): ContainerInterface
    {
        $services = [
            'probe' => new KernelControllerReturnProbe(),
            OuterMiddleware::class => new OuterMiddleware(),
        ];

        return new readonly class($services) implements ContainerInterface {
            /**
             * @param array<string, object> $services
             */
            public function __construct(private array $services) {}

            public function get(string $id): mixed
            {
                return $this->services[$id] ?? throw new RuntimeException('Unbound service: ' . $id);
            }

            public function has(string $id): bool
            {
                return isset($this->services[$id]);
            }
        };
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

    public function response(): Response
    {
        return new Response('created', 201);
    }

    public function nothing(): void {}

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
