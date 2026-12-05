<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Security;

use Middag\Framework\Http\DependencyInjection\AccessConfigurationPass;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Security\CsrfTokenVerifierInterface;
use Middag\Framework\Http\Session\HostSessionStorage;
use Middag\Framework\Http\Session\SessionTarget;
use Middag\Framework\Tests\Http\Session\Fixture\ArrayHostSessionStorage;
use Middag\Framework\Tests\Http\Support\ContainerKernel;
use Middag\Framework\Tests\Http\Support\StatelessProbeVerifier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * The container gives a verifier built on the abstract one the host session
 * storage, so its stateless hook opens only when the host has no session; on a
 * composition without a host storage the hook stays closed.
 *
 * @internal
 */
#[CoversClass(AccessConfigurationPass::class)]
#[CoversClass(HttpKernelFactory::class)]
final class CsrfHostSessionWiringTest extends TestCase
{
    #[Test]
    public function aHostCompositionGivesTheVerifierTheHostStorage(): void
    {
        $kernel = $this->kernel(SessionTarget::Host, true);
        $verifier = $kernel->container->get(CsrfTokenVerifierInterface::class);
        $storage = $kernel->container->get('test.host_storage');

        self::assertInstanceOf(StatelessProbeVerifier::class, $verifier);
        self::assertInstanceOf(ArrayHostSessionStorage::class, $storage);

        $storage->active = false;
        self::assertTrue($verifier->isRequestValid(Request::create('/x', 'POST'), 'id'), 'the host has no session: the hook decides');

        $storage->active = true;
        self::assertFalse($verifier->isRequestValid(Request::create('/x', 'POST'), 'id'), 'the host session is open: the token decides');
    }

    #[Test]
    public function withoutAHostStorageTheHookStaysClosed(): void
    {
        $verifier = $this->kernel(SessionTarget::Standalone, false)->container->get(CsrfTokenVerifierInterface::class);

        self::assertInstanceOf(StatelessProbeVerifier::class, $verifier);
        self::assertFalse($verifier->isRequestValid(Request::create('/x', 'POST'), 'id'));
        self::assertSame(0, $verifier->hookCalls);
    }

    private function kernel(SessionTarget $target, bool $withStorage): ContainerKernel
    {
        $routes = new RouteCollection();
        $routes->add('read', new Route('/read', ['_controller' => static fn (): Response => new Response('read')]));

        return ContainerKernel::build(
            $routes,
            configure: static function (ContainerBuilder $container) use ($target, $withStorage): void {
                if ($withStorage) {
                    $container->register('test.host_storage', ArrayHostSessionStorage::class)->setPublic(true);
                    $container->setAlias(HostSessionStorage::class, 'test.host_storage')->setPublic(true);
                }

                $container->register(CsrfTokenVerifierInterface::class, StatelessProbeVerifier::class)
                    ->setArguments([true])
                    ->setPublic(true);

                HttpKernelFactory::registerSession($container, $target, SessionTarget::Standalone === $target ? ['mock_storage' => true] : []);
            },
        );
    }
}
