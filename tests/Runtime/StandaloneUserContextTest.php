<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Runtime;

use Middag\Framework\Bus\Context\UserContextStamp;
use Middag\Framework\Bus\Middleware\UserContextMiddleware;
use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\Container\TestServiceContainerPass;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\Internal\StandaloneBootstrap;
use Middag\Framework\Runtime\Internal\StandaloneUserContextResolver;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Tests\Bus\Fixture\UserContext\Throwing\ThrowingResolverModule;
use Middag\Framework\Tests\Bus\Fixture\UserContext\ThrowingUserContextResolver;
use Middag\Framework\Tests\Bus\Fixture\UserContext\UserContextModule;
use Middag\Framework\Tests\Bus\Support\BusContainer;
use Middag\Framework\Tests\Http\Support\StubAuthenticator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use stdClass;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\NoHandlerForMessageException;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * FW-008, "Who stamps the user context", in the standalone composition: with
 * an authenticator the bus asks it who is acting; without one the stack is
 * FrameworkBundle's; a resolver a module binds in build() counts.
 *
 * @internal
 */
#[CoversClass(StandaloneApp::class)]
#[CoversClass(StandaloneBootstrap::class)]
#[CoversClass(StandaloneUserContextResolver::class)]
final class StandaloneUserContextTest extends TestCase
{
    private const string APP = __DIR__ . '/../Fixtures/ComposedApp';

    public static function setUpBeforeClass(): void
    {
        (new Filesystem())->remove(self::APP . '/var');
    }

    protected function tearDown(): void
    {
        Environment::reset();
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
    }

    #[Test]
    public function aMessageSentWhileAUserIsAuthenticatedCarriesTheirId(): void
    {
        $app = $this->app(new StubAuthenticator(authenticated: true), AccessDefault::RequireLogin);
        $this->duringARequest($app);

        self::assertSame([1], $this->send($app));
    }

    #[Test]
    public function withNoRequestTheAuthenticatedCompositionSendsNullWithoutBuildingTheSession(): void
    {
        // dev: the native session storage, which the CLI SAPI refuses to build.
        $app = StandaloneApp::create(
            projectDir: self::APP,
            debug: true,
            authenticator: SessionAuthenticator::class,
            accessDefault: AccessDefault::RequireLogin,
            environment: 'dev',
            transports: ['async' => 'in-memory://', 'failed' => 'in-memory://'],
            failureTransport: 'failed',
        );

        $bus = $app->container()->get('messenger.bus.default');
        self::assertInstanceOf(MessageBus::class, $bus);

        // dev keeps no test locator: the envelope the dispatch returns is the one sent.
        $sent = $bus->dispatch(new stdClass(), [new TransportNamesStamp(['async'])]);
        $stamp = $sent->last(UserContextStamp::class);
        self::assertInstanceOf(UserContextStamp::class, $stamp, 'a CLI command or a worker sends with no user; building the session would throw');
        self::assertNull($stamp->getUserId());
    }

    #[Test]
    public function aWorkerHandlesAReceivedMessageWithoutBuildingTheResolver(): void
    {
        $app = $this->app(new StubAuthenticator(authenticated: true), AccessDefault::RequireLogin, resolver: ThrowingUserContextResolver::class);
        $bus = $app->container()->get('messenger.bus.default');
        self::assertInstanceOf(MessageBus::class, $bus);

        $this->expectException(NoHandlerForMessageException::class);

        // A resolver that cannot be built is never built for a received envelope.
        $bus->dispatch(new stdClass(), [new ReceivedStamp('async')]);
    }

    #[Test]
    public function aMessageSentWithNobodyAuthenticatedCarriesAnExplicitNull(): void
    {
        $app = $this->app(new StubAuthenticator(authenticated: false), AccessDefault::RequireLogin);
        $this->duringARequest($app);

        self::assertSame([null], $this->send($app));
    }

    #[Test]
    public function withoutAnAuthenticatorTheStackIsFrameworkBundlesAndNothingIsStamped(): void
    {
        $app = $this->app(NoAuthenticator::None, AccessDefault::Public);
        $bus = $app->container()->get('messenger.bus.default');
        self::assertInstanceOf(MessageBus::class, $bus);

        self::assertNotContains(UserContextMiddleware::class, BusContainer::stack($bus));
        $bus->dispatch(new stdClass(), [new TransportNamesStamp(['async'])]);
        self::assertNull($this->transport($app)->getSent()[0]->last(UserContextStamp::class));
    }

    #[Test]
    public function aResolverBoundByAModuleStampsTheBus(): void
    {
        $app = $this->app(NoAuthenticator::None, AccessDefault::Public, [UserContextModule::class]);

        self::assertSame(['module-user'], $this->send($app));
    }

    /**
     * @param list<class-string>        $modules
     * @param null|class-string<object> $resolver bound in place of the composition's, by a module of the test
     */
    private function app(AuthenticatorInterface|NoAuthenticator $authenticator, AccessDefault $access, array $modules = [], ?string $resolver = null): StandaloneApp
    {
        ThrowingResolverModule::$resolver = $resolver;

        return StandaloneApp::create(
            projectDir: self::APP,
            debug: true,
            authenticator: $authenticator,
            accessDefault: $access,
            environment: 'test',
            modules: null === $resolver ? $modules : [...$modules, ThrowingResolverModule::class],
            transports: ['async' => 'in-memory://', 'failed' => 'in-memory://'],
            failureTransport: 'failed',
        );
    }

    /**
     * @return list<null|int|string> the user ids of what reached the transport
     */
    private function send(StandaloneApp $app): array
    {
        $bus = $app->container()->get('messenger.bus.default');
        self::assertInstanceOf(MessageBus::class, $bus);
        $bus->dispatch(new stdClass(), [new TransportNamesStamp(['async'])]);

        return array_map(static function (Envelope $envelope): int|string|null {
            $stamp = $envelope->last(UserContextStamp::class);
            self::assertInstanceOf(UserContextStamp::class, $stamp);

            return $stamp->getUserId();
        }, $this->transport($app)->getSent());
    }

    private function duringARequest(StandaloneApp $app): void
    {
        $stack = $app->container()->get(HttpKernelFactory::REQUEST_STACK_ID);
        self::assertInstanceOf(RequestStack::class, $stack);
        $stack->push(Request::create('/'));
    }

    private function transport(StandaloneApp $app): InMemoryTransport
    {
        $locator = $app->container()->get(TestServiceContainerPass::ID);
        self::assertInstanceOf(ContainerInterface::class, $locator);
        $transport = $locator->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }
}
