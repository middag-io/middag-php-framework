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

use LogicException;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Inertia\InertiaAdapter;
use Middag\Framework\Http\Inertia\InertiaConfiguration;
use Middag\Framework\Http\Inertia\InertiaFactory;
use Middag\Framework\Http\Inertia\InertiaManager;
use Middag\Framework\Http\Inertia\InertiaRequestListener;
use Middag\Framework\Http\Inertia\InertiaVersionManager;
use Middag\Framework\Http\Inertia\SharedPropsProviderInterface;
use Middag\Framework\Tests\Http\Inertia\Support\FixedSharedProps;
use Middag\Framework\Tests\Http\Inertia\Support\InertiaKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Shared props come only from tagged provider services of the component's own
 * container, through the single writer {@see InertiaRequestListener}.
 *
 * @internal
 */
#[CoversClass(InertiaRequestListener::class)]
#[CoversClass(HttpKernelFactory::class)]
final class SharedPropsProviderTest extends TestCase
{
    protected function setUp(): void
    {
        $this->clear();
    }

    protected function tearDown(): void
    {
        $this->clear();
    }

    #[Test]
    public function anAutoconfiguredProviderIsAPrivateTaggedServiceWhosePropsReachThePage(): void
    {
        $kernel = InertiaKernel::build(new InertiaConfiguration(), [
            '/page' => static fn (Request $request): mixed => InertiaFactory::render('Page', [], $request),
        ], sharedProps: ['app.locale_props' => ['locale' => 'en']]);

        $page = json_decode((string) $kernel->handle(InertiaKernel::inertiaRequest('/page'))->getContent(), true);

        self::assertIsArray($page);
        self::assertSame('en', $page['props']['locale']);
        $container = $kernel->harness->container;
        self::assertInstanceOf(ContainerBuilder::class, $container);
        $definition = $container->findDefinition('app.locale_props');
        self::assertFalse($definition->isPublic(), 'a provider is private');
        self::assertTrue($definition->hasTag(SharedPropsProviderInterface::TAG), 'the interface autoconfigures the tag');
    }

    #[Test]
    public function providersRunInTheOrderOfTheTagPriority(): void
    {
        $shared = [];
        $kernel = InertiaKernel::build(new InertiaConfiguration(), [
            '/page' => static function () use (&$shared): Response {
                $shared = array_keys(InertiaManager::getShared());

                return new Response('ok');
            },
        ], static function (ContainerBuilder $container): void {
            $container->register('app.low', FixedSharedProps::class)->setArguments([['low' => 1]])
                ->addTag(SharedPropsProviderInterface::TAG, ['priority' => -10]);
            $container->register('app.high', FixedSharedProps::class)->setArguments([['high' => 1]])
                ->addTag(SharedPropsProviderInterface::TAG, ['priority' => 10]);
            $container->register('app.default', FixedSharedProps::class)->setArguments([['default' => 1]])
                ->addTag(SharedPropsProviderInterface::TAG);
        });

        $kernel->handle(Request::create('/page'));

        self::assertSame(['high', 'default', 'low'], $shared);
    }

    #[Test]
    public function twoProvidersOfTheSameKeyFailNamingBoth(): void
    {
        $kernel = InertiaKernel::build(new InertiaConfiguration(), [
            '/page' => static fn (): Response => new Response('ok'),
        ], sharedProps: [
            'app.first' => ['identity' => 'alice'],
            'app.second' => ['identity' => 'bob'],
        ]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The Inertia shared prop "identity" is returned by two providers, "app.first" and "app.second"');
        $kernel->handle(Request::create('/page'));
    }

    #[Test]
    #[DataProvider('reservedProps')]
    public function aProviderThatReturnsAReservedPropFailsNamingTheOwner(string $key, string $owner): void
    {
        $listener = new InertiaRequestListener(new RequestStack(), new InertiaConfiguration(), sharedProps: ['app.clash' => new FixedSharedProps([$key => 1])]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageMatches(sprintf('/"app\.clash" returned the reserved prop "%s", which .*%s writes/', $key, $owner));
        $listener->onRequest($this->event(HttpKernelInterface::MAIN_REQUEST));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function reservedProps(): iterable
    {
        yield 'flash' => ['flash', 'FlashShareListener'];

        yield 'errors' => ['errors', 'FlashShareListener'];

        yield 'csrfToken' => ['csrfToken', 'CsrfTokenShareListener'];
    }

    #[Test]
    public function aProviderThatReturnsAnEmptyKeyFails(): void
    {
        $listener = new InertiaRequestListener(new RequestStack(), new InertiaConfiguration(), sharedProps: ['app.bad' => new FixedSharedProps(['' => 1])]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('"app.bad"');
        $listener->onRequest($this->event(HttpKernelInterface::MAIN_REQUEST));
    }

    #[Test]
    public function providersRunOnlyOnTheMainRequestOfAConfiguredKernel(): void
    {
        $calls = 0;
        $provider = new FixedSharedProps(['count' => static function () use (&$calls): int {
            return ++$calls;
        }]);

        (new InertiaRequestListener(new RequestStack(), new InertiaConfiguration(), sharedProps: [$provider]))
            ->onRequest($this->event(HttpKernelInterface::SUB_REQUEST));
        (new InertiaRequestListener(new RequestStack(), null, sharedProps: [$provider]))
            ->onRequest($this->event(HttpKernelInterface::MAIN_REQUEST));

        self::assertSame(0, $calls);
        self::assertSame([], InertiaManager::getShared());

        (new InertiaRequestListener(new RequestStack(), new InertiaConfiguration(), sharedProps: [$provider]))
            ->onRequest($this->event(HttpKernelInterface::MAIN_REQUEST));

        self::assertSame(1, $calls);
        self::assertSame(['count' => 1], InertiaManager::getShared());
    }

    #[Test]
    public function aProviderReceivesTheMainRequest(): void
    {
        $event = $this->event(HttpKernelInterface::MAIN_REQUEST);
        $provider = new FixedSharedProps(['path' => static fn (Request $request): Request => $request]);

        (new InertiaRequestListener(new RequestStack(), new InertiaConfiguration(), sharedProps: [$provider]))->onRequest($event);

        self::assertSame($event->getRequest(), InertiaManager::getShared()['path']);
    }

    private function event(int $type): RequestEvent
    {
        return new RequestEvent($this->createStub(HttpKernelInterface::class), Request::create('/'), $type);
    }

    private function clear(): void
    {
        InertiaAdapter::reset();
        InertiaFactory::reset();
        InertiaVersionManager::reset();
        InertiaManager::flush();
    }
}
