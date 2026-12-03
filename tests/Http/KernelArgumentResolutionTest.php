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

use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use LogicException;
use Middag\Framework\Http\HttpKernel;
use Middag\Framework\Http\Resolver\BackedEnumResolver;
use Middag\Framework\Http\Resolver\DateTimeResolver;
use Middag\Framework\Http\Resolver\DefaultValueResolver;
use Middag\Framework\Http\Resolver\MethodParameterResolver;
use Middag\Framework\Http\Resolver\RouteParameterResolver;
use Middag\Framework\Http\Resolver\UidResolver;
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
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Attribute\ValueResolver;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The argument resolution Symfony's ArgumentResolver performs beyond plain
 * route scalars, through the kernel: an absent nullable argument is null, a
 * default applies, a variadic is spread, a backed enum, a date and a uid are
 * built from the route value (an invalid value is a 404), and Symfony's
 * value resolver attributes are refused instead of being ignored.
 *
 * @internal
 */
#[CoversClass(HttpKernel::class)]
#[CoversClass(MethodParameterResolver::class)]
#[CoversClass(DefaultValueResolver::class)]
#[CoversClass(BackedEnumResolver::class)]
#[CoversClass(DateTimeResolver::class)]
#[CoversClass(UidResolver::class)]
#[CoversClass(RouteParameterResolver::class)]
final class KernelArgumentResolutionTest extends TestCase
{
    #[Test]
    public function anAbsentNullableScalarIsNull(): void
    {
        self::assertSame('{"page":null}', $this->body($this->get('/nullable', ['nullable', '/nullable'])));
    }

    #[Test]
    public function anAbsentNullableServiceIsNull(): void
    {
        self::assertSame('{"service":null}', $this->body($this->get('/unbound', ['unbound', '/unbound'])));
    }

    #[Test]
    public function anAbsentArgumentGetsItsDefault(): void
    {
        self::assertSame('{"status":"open","page":1}', $this->body($this->get('/defaults', ['defaults', '/defaults'])));
    }

    #[Test]
    public function anAbsentUntypedArgumentIsStillAnError(): void
    {
        $body = $this->debugBody($this->get('/untyped', ['untyped', '/untyped'], true));

        self::assertSame(RuntimeException::class, $body['debug']['exception'] ?? null);
        self::assertStringContainsString("'value' is missing", (string) ($body['debug']['message'] ?? ''));
    }

    #[Test]
    public function aVariadicGetsTheArrayRouteValueSpreadAndCoerced(): void
    {
        $routes = new RouteCollection();
        $routes->add('tags', new Route('/tags', ['_controller' => ['probe', 'tags'], 'tags' => ['a', 'b']]));
        $routes->add('ids', new Route('/ids', ['_controller' => ['probe', 'ids'], 'ids' => ['1', '02']]));

        self::assertSame('{"tags":["a","b"]}', $this->body($this->kernel($routes)->handle($this->request('/tags'))));
        self::assertSame('{"ids":[1,2]}', $this->body($this->kernel($routes)->handle($this->request('/ids'))));
    }

    #[Test]
    public function aVariadicValueThatIsNotAnIntIsNotFound(): void
    {
        $routes = new RouteCollection();
        $routes->add('ids', new Route('/ids', ['_controller' => ['probe', 'ids'], 'ids' => ['1', 'abc']]));

        self::assertSame(404, $this->kernel($routes)->handle($this->request('/ids'))->getStatusCode());
    }

    #[Test]
    public function aVariadicRouteValueThatIsNotAnArrayIsAnError(): void
    {
        $routes = new RouteCollection();
        $routes->add('tags', new Route('/tags/{tags}', ['_controller' => ['probe', 'tags']]));

        $body = $this->debugBody($this->kernel($routes, true)->handle($this->request('/tags/a')));

        self::assertSame(InvalidArgumentException::class, $body['debug']['exception'] ?? null);
    }

    #[Test]
    public function aVariadicWithoutRouteValueIsAnError(): void
    {
        $body = $this->debugBody($this->get('/tags', ['tags', '/tags'], true));

        self::assertSame(RuntimeException::class, $body['debug']['exception'] ?? null);
    }

    #[Test]
    public function aBackedEnumIsBuiltFromTheRouteValue(): void
    {
        self::assertSame('{"status":"closed"}', $this->body($this->get('/status/closed', ['status', '/status/{status}'])));
        self::assertSame('{"level":2}', $this->body($this->get('/level/02', ['level', '/level/{level}'])));
    }

    #[Test]
    #[DataProvider('invalidRouteValues')]
    public function anInvalidRouteValueIsNotFound(string $path, string $routePath): void
    {
        $action = explode('/', $routePath)[1];

        $response = $this->get($path, [$action, $routePath]);

        self::assertSame(404, $response->getStatusCode());
        // The body never echoes the client's value or an internal class name.
        $segment = (string) array_slice(explode('/', $path), -1)[0];
        self::assertStringNotContainsString($segment, (string) $response->getBody());
        self::assertStringNotContainsString('Fixture', (string) $response->getBody());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidRouteValues(): iterable
    {
        yield 'string-backed enum' => ['/status/archived', '/status/{status}'];

        yield 'int-backed enum, unknown case' => ['/level/9', '/level/{level}'];

        yield 'int-backed enum, not a number' => ['/level/high', '/level/{level}'];

        yield 'date' => ['/day/not-a-date', '/day/{day}'];

        yield 'uuid' => ['/uuid/not-a-uuid', '/uuid/{id}'];

        yield 'ulid' => ['/ulid/not-a-ulid', '/ulid/{id}'];
    }

    #[Test]
    public function aDateIsParsedFromTheRouteValue(): void
    {
        self::assertSame(
            '{"class":"DateTimeImmutable","day":"2026-01-02"}',
            $this->body($this->get('/day/2026-01-02', ['day', '/day/{day}'])),
        );
        self::assertSame(
            '{"class":"DateTimeImmutable","day":"1970-01-02"}',
            $this->body($this->get('/day/86400', ['day', '/day/{day}'])),
            'a non-negative integer is a Unix timestamp',
        );
    }

    #[Test]
    public function anAbsentNullableDateIsNull(): void
    {
        self::assertSame('{"since":null}', $this->body($this->get('/since', ['since', '/since'])));
    }

    #[Test]
    public function aUidIsBuiltFromTheRouteValue(): void
    {
        $uuid = '0193a6ae-4ca8-7b7c-9f3e-2b1c3d4e5f60';
        $ulid = '01ARZ3NDEKTSV4RRFFQ69G5FAV';

        self::assertSame('{"id":"' . $uuid . '"}', $this->body($this->get('/uuid/' . $uuid, ['uuid', '/uuid/{id}'])));
        self::assertSame('{"id":"' . $ulid . '"}', $this->body($this->get('/ulid/' . $ulid, ['ulid', '/ulid/{id}'])));
    }

    #[Test]
    #[DataProvider('valueResolverAttributeActions')]
    public function aSymfonyValueResolverAttributeIsRefused(string $action): void
    {
        $body = $this->debugBody($this->get('/' . $action . '?q=5', [$action, '/' . $action], true));

        self::assertSame(LogicException::class, $body['debug']['exception'] ?? null);
        self::assertStringContainsString('is not supported', (string) ($body['debug']['message'] ?? ''));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function valueResolverAttributeActions(): iterable
    {
        yield '#[MapQueryParameter]' => ['mapQuery'];

        yield '#[MapRequestPayload]' => ['mapPayload'];

        yield '#[ValueResolver]' => ['valueResolver'];
    }

    #[Test]
    public function aSymfonyValueResolverAttributeOnAClosureIsRefused(): void
    {
        $routes = new RouteCollection();
        $routes->add('search', new Route('/search', [
            '_controller' => static fn (#[MapQueryParameter] ?string $q = null): array => ['q' => $q],
        ]));

        $body = $this->debugBody($this->kernel($routes, true)->handle($this->request('/search?q=x')));

        self::assertSame(LogicException::class, $body['debug']['exception'] ?? null);
        self::assertStringContainsString('#[MapQueryParameter]', (string) ($body['debug']['message'] ?? ''));
    }

    /**
     * @param array{string, string} $route action and route path
     */
    private function get(string $path, array $route, bool $debug = false): ResponseInterface
    {
        [$action, $routePath] = $route;
        $routes = new RouteCollection();
        $routes->add($action, new Route($routePath, ['_controller' => ['probe', $action]]));

        return $this->kernel($routes, $debug)->handle($this->request($path));
    }

    private function body(ResponseInterface $response): string
    {
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return (string) $response->getBody();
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

    private function request(string $path): ServerRequest
    {
        return (new ServerRequest('GET', $path))->withHeader('Accept', 'application/json');
    }

    private function kernel(RouteCollection $routes, bool $debug = false): HttpKernel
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
        $services = ['probe' => new KernelArgumentResolutionProbe()];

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
enum KernelArgumentStatus: string
{
    case Open = 'open';

    case Closed = 'closed';
}

/**
 * @internal
 */
enum KernelArgumentLevel: int
{
    case Low = 1;

    case High = 2;
}

/**
 * @internal
 */
final class KernelArgumentUnboundService {}

/**
 * @internal
 */
final class KernelArgumentResolutionProbe
{
    /**
     * @return array<string, mixed>
     */
    public function nullable(?int $page): array
    {
        return ['page' => $page];
    }

    /**
     * @return array<string, mixed>
     */
    public function unbound(?KernelArgumentUnboundService $service): array
    {
        return ['service' => $service];
    }

    /**
     * @return array<string, mixed>
     */
    public function defaults(KernelArgumentStatus $status = KernelArgumentStatus::Open, int $page = 1): array
    {
        return ['status' => $status, 'page' => $page];
    }

    /**
     * @param mixed $value
     *
     * @return array<string, mixed>
     */
    public function untyped($value): array
    {
        return ['value' => $value];
    }

    /**
     * @return array<string, mixed>
     */
    public function tags(string ...$tags): array
    {
        return ['tags' => $tags];
    }

    /**
     * @return array<string, mixed>
     */
    public function ids(int ...$ids): array
    {
        return ['ids' => $ids];
    }

    /**
     * @return array<string, mixed>
     */
    public function status(KernelArgumentStatus $status): array
    {
        return ['status' => $status];
    }

    /**
     * @return array<string, mixed>
     */
    public function level(KernelArgumentLevel $level): array
    {
        return ['level' => $level];
    }

    /**
     * @return array<string, mixed>
     */
    public function day(DateTimeInterface $day): array
    {
        return ['class' => $day::class, 'day' => $day->format('Y-m-d')];
    }

    /**
     * @return array<string, mixed>
     */
    public function since(?DateTimeImmutable $since): array
    {
        return ['since' => $since];
    }

    /**
     * @return array<string, mixed>
     */
    public function uuid(Uuid $id): array
    {
        return ['id' => $id->toRfc4122()];
    }

    /**
     * @return array<string, mixed>
     */
    public function ulid(Ulid $id): array
    {
        return ['id' => $id->toBase32()];
    }

    /**
     * @return array<string, mixed>
     */
    public function mapQuery(#[MapQueryParameter] int $q = 0): array
    {
        return ['q' => $q];
    }

    /**
     * @return array<string, mixed>
     */
    public function mapPayload(#[MapRequestPayload] ?KernelArgumentUnboundService $payload = null): array
    {
        return ['payload' => $payload];
    }

    /**
     * @return array<string, mixed>
     */
    public function valueResolver(#[ValueResolver('custom')] ?string $q = null): array
    {
        return ['q' => $q];
    }
}
