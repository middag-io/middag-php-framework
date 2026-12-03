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

use Middag\Framework\Http\HttpKernel;
use Middag\Framework\Http\Inertia\InertiaManager;
use Middag\Framework\Http\Inertia\InertiaVersionManager;
use Middag\Framework\Http\Request\DtoHydrator;
use Middag\Framework\Http\Request\ValidationErrorBag;
use Middag\Framework\Http\Serializer\SerializerFactory;
use Middag\Framework\Tests\Http\Fixture\SerializerParityController;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * The serializer the kernel uses for `#[ValidatedDto]` input and Inertia
 * props is wired like a Symfony application's: serializer attributes are
 * honoured and dates, Uids and enums have their own normalizers.
 *
 * @internal
 */
#[CoversClass(SerializerFactory::class)]
#[CoversClass(DtoHydrator::class)]
#[CoversClass(ValidationErrorBag::class)]
final class SerializerParityKernelTest extends TestCase
{
    protected function setUp(): void
    {
        InertiaVersionManager::setVersion('v1');
        InertiaManager::flush();
    }

    protected function tearDown(): void
    {
        InertiaManager::flush();
    }

    #[Test]
    public function validatedDtoHonoursSerializerAttributesAndDenormalizesDatesAndUids(): void
    {
        $response = $this->post([
            'title' => 'Printer down',
            'role' => 'admin',
            'due_at' => '2026-12-24',
            'reference' => '0192f0a4-7c1e-7d3a-9b1e-2f3c4d5e6f70',
            'tags' => ['hardware'],
            'payment' => ['type' => 'card', 'last4' => '4242'],
        ]);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([
            'subject' => 'Printer down',
            'role' => 'requester',
            'due_at' => '2026-12-24',
            'reference' => '0192f0a4-7c1e-7d3a-9b1e-2f3c4d5e6f70',
            'tags' => ['hardware'],
            'payment' => '4242',
        ], $this->json($response));
    }

    #[Test]
    public function invalidDateUidAndIndexedItemAreFieldErrorsUnderTheirWireKeys(): void
    {
        $response = $this->post([
            'title' => '',
            'due_at' => 'not a date',
            'reference' => 'not-a-uuid',
            'tags' => ['ok', ''],
        ]);

        self::assertSame(422, $response->getStatusCode());

        $errors = $this->json($response)['errors'];
        self::assertIsArray($errors);
        self::assertSame(['title', 'due_at', 'reference', 'tags.1'], array_keys($errors));
    }

    #[Test]
    public function inertiaObjectPropsHonourSerializerAttributesAndNormalizeDatesUidsAndEnums(): void
    {
        $routes = new RouteCollection();
        $routes->add('show', (new Route('/account', ['_controller' => [SerializerParityController::class, 'show']]))->setMethods(['GET']));

        $request = (new ServerRequest('GET', '/account'))
            ->withHeader('X-Inertia', 'true')
            ->withHeader('X-Inertia-Version', 'v1');

        $response = $this->kernel($routes)->handle($request);

        self::assertSame(200, $response->getStatusCode());

        $props = $this->json($response)['props'];
        self::assertIsArray($props);
        self::assertSame([
            'birthday' => '1990-05-17',
            'display_name' => 'Ada',
            'id' => '0192f0a4-7c1e-7d3a-9b1e-2f3c4d5e6f70',
            'createdAt' => '2026-01-02T03:04:05+00:00',
            'timezone' => 'America/Sao_Paulo',
            'trial' => 'P0Y0M14DT0H0M0S',
            'status' => 'active',
        ], $props['account']);
        self::assertSame(['child' => ['name' => 'child'], 'name' => 'root'], $props['tree']);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function post(array $body): ResponseInterface
    {
        $routes = new RouteCollection();
        $routes->add('store', (new Route('/tickets', ['_controller' => [SerializerParityController::class, 'store']]))->setMethods(['POST']));

        $request = (new ServerRequest('POST', '/tickets'))
            ->withHeader('Accept', 'application/json')
            ->withParsedBody($body);

        return $this->kernel($routes)->handle($request);
    }

    /**
     * @return array<string, mixed>
     */
    private function json(ResponseInterface $response): array
    {
        $decoded = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private function kernel(RouteCollection $routes): HttpKernel
    {
        $psr17 = new Psr17Factory();

        return new HttpKernel(
            new class implements ContainerInterface {
                public function get(string $id): mixed
                {
                    if ($id === SerializerParityController::class) {
                        return new SerializerParityController();
                    }

                    throw new RuntimeException('Unbound service: ' . $id);
                }

                public function has(string $id): bool
                {
                    return $id === SerializerParityController::class;
                }
            },
            $routes,
            new RequestContext(),
            new HttpFoundationFactory(),
            new PsrHttpFactory($psr17, $psr17, $psr17, $psr17),
        );
    }
}
