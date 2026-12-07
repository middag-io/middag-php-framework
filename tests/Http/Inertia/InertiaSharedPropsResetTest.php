<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Inertia;

use Middag\Framework\Bus\DependencyInjection\MessengerDefinitions;
use Middag\Framework\Http\Inertia\InertiaConfiguration;
use Middag\Framework\Http\Inertia\InertiaFactory;
use Middag\Framework\Http\Inertia\InertiaManager;
use Middag\Framework\Http\Inertia\InertiaRequestListener;
use Middag\Framework\Http\Inertia\InertiaSharedPropsResetter;
use Middag\Framework\Tests\Http\Inertia\Support\FixedSharedProps;
use Middag\Framework\Tests\Http\Inertia\Support\InertiaKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Shared props do not leak into the next request.
 *
 * @internal
 */
#[CoversClass(InertiaSharedPropsResetter::class)]
final class InertiaSharedPropsResetTest extends TestCase
{
    protected function setUp(): void
    {
        InertiaManager::flush();
        InertiaFactory::reset();
    }

    protected function tearDown(): void
    {
        InertiaManager::flush();
        InertiaFactory::reset();
    }

    #[Test]
    public function theResetterFlushesWhatItsListenerWrote(): void
    {
        $listener = new InertiaRequestListener(new RequestStack(), new InertiaConfiguration(), sharedProps: [new FixedSharedProps(['identity' => 'alice'])]);
        $listener->onRequest($this->mainRequestEvent());
        InertiaManager::share('flash', ['ok']);

        (new InertiaSharedPropsResetter($listener))->reset();

        self::assertSame([], InertiaManager::getShared());
        self::assertFalse($listener->hasRecorded());
    }

    #[Test]
    public function theResetterOfAComponentThatWroteNothingKeepsTheProps(): void
    {
        InertiaManager::share('identity', 'serving');
        $guest = new InertiaRequestListener(new RequestStack(), new InertiaConfiguration());

        (new InertiaSharedPropsResetter($guest))->reset();

        self::assertSame(['identity' => 'serving'], InertiaManager::getShared());
    }

    #[Test]
    public function terminateFlushesTheSharedPropsThroughTheServicesResetter(): void
    {
        $kernel = InertiaKernel::build(
            new InertiaConfiguration(),
            ['/page' => static fn (): Response => new Response('ok')],
            static function (ContainerBuilder $container): void {
                $class = MessengerDefinitions::servicesResetterClass();
                self::assertNotNull($class);
                $container->register(MessengerDefinitions::SERVICES_RESETTER, $class)->setArguments([new IteratorArgument([]), []]);
            },
            ['app.identity_props' => ['identity' => 'alice']],
        );
        $request = Request::create('/page');
        $response = $kernel->handle($request);

        self::assertArrayHasKey('identity', InertiaManager::getShared());

        $kernel->terminate($request, $response);

        self::assertSame([], InertiaManager::getShared());
    }

    private function mainRequestEvent(): RequestEvent
    {
        return new RequestEvent($this->createStub(HttpKernelInterface::class), Request::create('/'), HttpKernelInterface::MAIN_REQUEST);
    }
}
