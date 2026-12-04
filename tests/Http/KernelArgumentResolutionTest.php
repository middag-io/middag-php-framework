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
use Middag\Framework\Http\ArgumentResolver\RouteScalarValueResolver;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Attribute\ValueResolver;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The argument resolution Symfony's ArgumentResolver performs beyond plain
 * route scalars, through the kernel: an absent nullable argument is null, a
 * default applies, a variadic is spread, a backed enum, a date and a uid are
 * built from the route value (an invalid value is a 404), and Symfony's
 * value resolver attributes (`#[MapQueryParameter]`, `#[MapRequestPayload]`,
 * `#[ValueResolver]`) are applied.
 *
 * @internal
 */
#[CoversClass(RouteScalarValueResolver::class)]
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

        // Symfony's own error for an argument no resolver supplies.
        self::assertTrue(is_a((string) ($body['debug']['exception'] ?? ''), RuntimeException::class, true));
        self::assertStringContainsString('Could not resolve argument $value of', (string) ($body['debug']['message'] ?? ''));
    }

    #[Test]
    public function aVariadicGetsTheArrayRouteValueSpreadAndCoerced(): void
    {
        $routes = new RouteCollection();
        $routes->add('tags', new Route('/tags', ['_controller' => [KernelArgumentResolutionProbe::class, 'tags'], 'tags' => ['a', 'b']]));
        $routes->add('ids', new Route('/ids', ['_controller' => [KernelArgumentResolutionProbe::class, 'ids'], 'ids' => ['1', '02']]));

        self::assertSame('{"tags":["a","b"]}', $this->body($this->kernel($routes)->handle($this->request('/tags'))));
        self::assertSame('{"ids":[1,2]}', $this->body($this->kernel($routes)->handle($this->request('/ids'))));
    }

    /**
     * The raw values of the array route value are spread as they are (Symfony's
     * variadic resolver); an element the action's type refuses is an error of
     * the developer, not a missing page. The array comes from a listener or a
     * route default, never from the URL.
     */
    #[Test]
    public function aVariadicValueThatIsNotAnIntIsAServerError(): void
    {
        $routes = new RouteCollection();
        $routes->add('ids', new Route('/ids', ['_controller' => [KernelArgumentResolutionProbe::class, 'ids'], 'ids' => ['1', 'abc']]));

        self::assertSame(500, $this->kernel($routes)->handle($this->request('/ids'))->getStatusCode());
    }

    #[Test]
    public function aVariadicRouteValueThatIsNotAnArrayIsAnError(): void
    {
        $routes = new RouteCollection();
        $routes->add('tags', new Route('/tags/{tags}', ['_controller' => [KernelArgumentResolutionProbe::class, 'tags']]));

        $body = $this->debugBody($this->kernel($routes, true)->handle($this->request('/tags/a')));

        self::assertSame(InvalidArgumentException::class, $body['debug']['exception'] ?? null);
    }

    #[Test]
    public function aVariadicWithoutRouteValueIsAnError(): void
    {
        $body = $this->debugBody($this->get('/tags', ['tags', '/tags'], true));

        self::assertTrue(is_a((string) ($body['debug']['exception'] ?? ''), RuntimeException::class, true));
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
    public function aUidRouteDefaultThatIsAlreadyAnObjectReachesTheActionAsTheSameInstance(): void
    {
        $uuid = Uuid::v7();
        $received = null;
        $routes = new RouteCollection();
        $routes->add('object', new Route('/object', [
            'id' => $uuid,
            '_controller' => static function (Uuid $id) use (&$received): Response {
                $received = $id;

                return new Response('ok');
            },
        ]));

        self::assertSame(200, $this->kernel($routes)->handle($this->request('/object'))->getStatusCode());
        self::assertSame($uuid, $received);
    }

    #[Test]
    public function aUidRequestAttributeSetByARequestListenerReachesTheActionAsTheSameInstance(): void
    {
        $uuid = Uuid::v7();
        $received = null;
        $routes = new RouteCollection();
        $routes->add('listener', new Route('/listener', [
            '_controller' => static function (Uuid $id) use (&$received): Response {
                $received = $id;

                return new Response('ok');
            },
        ]));

        $harness = $this->kernel($routes)->build();
        $dispatcher = $harness->container()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        // Below the router listener (priority 32): the attribute is set after routing.
        $dispatcher->addListener(KernelEvents::REQUEST, static function (RequestEvent $event) use ($uuid): void {
            $event->getRequest()->attributes->set('id', $uuid);
        }, 0);

        self::assertSame(200, $harness->handle($this->request('/listener'))->getStatusCode());
        self::assertSame($uuid, $received);
    }

    #[Test]
    #[DataProvider('valueResolverAttributeActions')]
    public function aSymfonyValueResolverAttributeIsApplied(string $action, string $method, string $uri, string $content, string $expected): void
    {
        $routes = new RouteCollection();
        $routes->add($action, new Route('/' . $action, ['_controller' => [KernelArgumentResolutionProbe::class, $action]]));

        $request = (new ServerRequest($method, $uri, ['Accept' => 'application/json', 'Content-Type' => 'application/json'], $content));

        self::assertSame($expected, $this->body($this->kernel($routes, true)->handle($request)));
    }

    /**
     * @return iterable<string, array{string, string, string, string, string}>
     */
    public static function valueResolverAttributeActions(): iterable
    {
        yield '#[MapQueryParameter]' => ['mapQuery', 'GET', '/mapQuery?q=5', '', '{"q":5}'];

        yield '#[MapRequestPayload]' => ['mapPayload', 'POST', '/mapPayload', '{"q":5}', '{"payload":{"q":5}}'];

        yield '#[ValueResolver]' => ['valueResolver', 'GET', '/valueResolver?q=5', '', '{"q":"from-custom-resolver"}'];
    }

    #[Test]
    public function aSymfonyValueResolverAttributeOnAClosureIsApplied(): void
    {
        $routes = new RouteCollection();
        $routes->add('search', new Route('/search', [
            '_controller' => static fn (#[MapQueryParameter] ?string $q = null): array => ['q' => $q],
        ]));

        self::assertSame('{"q":"x"}', $this->body($this->kernel($routes, true)->handle($this->request('/search?q=x'))));
    }

    /**
     * @param array{string, string} $route action and route path
     */
    private function get(string $path, array $route, bool $debug = false): ResponseInterface
    {
        [$action, $routePath] = $route;
        $routes = new RouteCollection();
        $routes->add($action, new Route($routePath, ['_controller' => [KernelArgumentResolutionProbe::class, $action]]));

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

    private function kernel(RouteCollection $routes, bool $debug = false): KernelHarness
    {
        return KernelHarness::create($routes)
            ->debug($debug)
            ->controller(KernelArgumentResolutionProbe::class)
            ->configure(static function (ContainerBuilder $container): void {
                // The resolver `#[ValueResolver('custom')]` names.
                $container->register('test.custom_resolver', KernelArgumentCustomResolver::class)
                    ->addTag('controller.targeted_value_resolver', ['name' => 'custom']);
            });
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
final class KernelArgumentPayload
{
    public int $q = 0;
}

/**
 * @internal
 */
final class KernelArgumentCustomResolver implements ValueResolverInterface
{
    /**
     * @return list<string>
     */
    public function resolve(Request $request, ArgumentMetadata $argument): array
    {
        return ['from-custom-resolver'];
    }
}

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
    public function mapPayload(#[MapRequestPayload] KernelArgumentPayload $payload): array
    {
        return ['payload' => ['q' => $payload->q]];
    }

    /**
     * @return array<string, mixed>
     */
    public function valueResolver(#[ValueResolver('custom')] ?string $q = null): array
    {
        return ['q' => $q];
    }
}
