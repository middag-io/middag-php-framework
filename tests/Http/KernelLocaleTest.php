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

use ArrayObject;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\RequestContext;

/**
 * The `_locale` of a route reaches `Request::getLocale()` through Symfony's
 * `LocaleListener`, after the router matched; a route with no `_locale` keeps
 * the kernel's default locale (`kernel.default_locale`, `en` when unset).
 *
 * @internal
 */
#[CoversNothing]
final class KernelLocaleTest extends TestCase
{
    #[Test]
    public function aLocaleInTheRoutePathIsTheRequestLocale(): void
    {
        $response = $this->send('/pt_BR/hello');

        self::assertSame(['locale' => 'pt_BR'], $this->json($response));
    }

    #[Test]
    public function aLocaleDefaultOfTheRouteIsTheRequestLocale(): void
    {
        self::assertSame(['locale' => 'es'], $this->json($this->send('/spanish')));
    }

    #[Test]
    public function aRouteWithoutALocaleKeepsTheDefaultLocale(): void
    {
        self::assertSame(['locale' => 'en'], $this->json($this->send('/plain')));
    }

    #[Test]
    public function theDefaultLocaleParameterIsTheFallback(): void
    {
        $response = $this->send('/plain', static function (ContainerBuilder $container): void {
            $container->setParameter('kernel.default_locale', 'de');
        });

        self::assertSame(['locale' => 'de'], $this->json($response));
    }

    #[Test]
    public function theRouterContextCarriesTheLocaleWhileTheActionRuns(): void
    {
        $seen = new ArrayObject();

        $response = $this->send('/fr/hello', static function (ContainerBuilder $container) use ($seen): void {
            $container->register(KernelLocaleContextSpy::class, KernelLocaleContextSpy::class)
                ->setArguments([new Reference(RequestContext::class), $seen])
                ->addTag('kernel.event_listener', ['event' => KernelEvents::CONTROLLER, 'method' => 'observe', 'priority' => 0]);
        });

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['fr'], $seen->getArrayCopy());
    }

    private function send(string $path, ?callable $configure = null): ResponseInterface
    {
        return $this->harness($configure)->handle((new ServerRequest('GET', $path))->withHeader('Accept', 'application/json'));
    }

    private function harness(?callable $configure = null): KernelHarness
    {
        return KernelHarness::create()
            ->controller(KernelLocaleProbe::class)
            ->route('hello', '/{_locale}/hello', [KernelLocaleProbe::class, 'locale'], ['GET'])
            ->route('spanish', '/spanish', [KernelLocaleProbe::class, 'locale'], ['GET'], ['_locale' => 'es'])
            ->route('plain', '/plain', [KernelLocaleProbe::class, 'locale'], ['GET'])
            ->build($configure === null ? null : $configure(...));
    }

    /**
     * @return array<string, mixed>
     */
    private function json(ResponseInterface $response): array
    {
        self::assertSame(200, $response->getStatusCode());

        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }
}

/**
 * @internal
 */
final readonly class KernelLocaleContextSpy
{
    /**
     * @param ArrayObject<int, mixed> $seen
     */
    public function __construct(private RequestContext $context, private ArrayObject $seen) {}

    public function observe(ControllerEvent $event): void
    {
        $this->seen->append($this->context->getParameter('_locale'));
    }
}

/**
 * @internal
 */
final class KernelLocaleProbe
{
    public function locale(Request $request): JsonResponse
    {
        return new JsonResponse(['locale' => $request->getLocale()]);
    }
}
