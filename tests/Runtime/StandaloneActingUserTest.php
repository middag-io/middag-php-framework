<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Runtime;

use Middag\Framework\Http\Auth\ActingUser;
use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Tests\Bus\Command\Fixture\RecordingLogger;
use Middag\Framework\Tests\Http\Support\StubAuthenticator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\KernelEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Each line of a request says the id of the person who acted, and writing one
 * never opens a session.
 *
 * @internal
 */
#[CoversClass(ActingUser::class)]
#[CoversClass(StandaloneApp::class)]
final class StandaloneActingUserTest extends TestCase
{
    private const string APP = __DIR__ . '/../Fixtures/SessionAuthApp';

    /** When a line is written: the event and its priority. */
    private const array MOMENTS = [
        'arrival' => [KernelEvents::REQUEST, 1000],
        'before the gate' => [KernelEvents::CONTROLLER, 200],
        'before the action' => [KernelEvents::CONTROLLER, 0],
        'after the action' => [KernelEvents::RESPONSE, 0],
        'at the end' => [KernelEvents::TERMINATE, 0],
    ];

    private RecordingLogger $logger;

    /** @var array<string, string> */
    private array $cookies = [];

    /** @var list<string> the moments whose line changed the state of the session */
    private array $changed = [];

    public static function setUpBeforeClass(): void
    {
        (new Filesystem())->remove(self::APP . '/var');
    }

    protected function setUp(): void
    {
        $this->logger = new RecordingLogger();
    }

    protected function tearDown(): void
    {
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
        Environment::reset();
    }

    #[Test]
    public function theLinesOfAPersonHaveTheirIdFromTheGateToTheEnd(): void
    {
        $app = $this->app(SessionAuthenticator::class);

        self::assertSame(200, $this->serve($app, 'POST', '/login')->getStatusCode());
        self::assertSame(
            ['arrival' => null, 'before the gate' => null, 'before the action' => null, 'after the action' => 7],
            array_slice($this->actors(), 0, 4),
            'on a public page, from the login on',
        );

        self::assertSame(200, $this->serve($app, 'GET', '/me')->getStatusCode());
        $actors = $this->actors();
        self::assertNull($actors['arrival'], 'the session is not open yet');
        self::assertSame(['before the action' => 7, 'after the action' => 7, 'at the end' => 7], array_slice($actors, 2), 'also after the session is closed');
        self::assertSame([], $this->changed);
    }

    #[Test]
    public function aLineNeverOpensTheSessionThatTheRequestNames(): void
    {
        $app = $this->app(SessionAuthenticator::class);
        $this->serve($app, 'POST', '/login');

        self::assertSame(200, $this->serve($app, 'GET', '/')->getStatusCode());
        self::assertSame([], $this->changed);
    }

    #[Test]
    public function aPersonWithNoSessionIsSaidOnceTheGateAcceptedThem(): void
    {
        self::assertSame(200, $this->serve($this->app(new StubAuthenticator(authenticated: true)), 'GET', '/me')->getStatusCode());

        self::assertSame(['arrival' => null, 'before the gate' => null, 'before the action' => 1, 'after the action' => 1, 'at the end' => 1], $this->actors());
        self::assertSame([], $this->changed);
    }

    #[Test]
    public function whoIsRefusedIsNobody(): void
    {
        self::assertSame(401, $this->serve($this->app(new StubAuthenticator(authenticated: false)), 'GET', '/me')->getStatusCode());

        self::assertSame([null], array_values(array_unique($this->actors())));
    }

    /**
     * @return array<string, null|int|string> the actor of each moment of the last request
     */
    private function actors(): array
    {
        $actors = [];

        foreach ($this->logger->records as $record) {
            if (isset(self::MOMENTS[$record['message']])) {
                $actors[$record['message']] = $record['context']['_trace']['actorId'] ?? null;
                self::assertArrayNotHasKey('onBehalfOfId', $record['context']['_trace']);
            }
        }

        return $actors;
    }

    private function serve(StandaloneApp $app, string $method, string $path): Response
    {
        $this->logger->records = [];
        $request = Request::create($path, $method, cookies: $this->cookies, server: ['HTTP_ACCEPT' => 'application/json', 'HTTP_ORIGIN' => 'http://localhost']);
        $response = $app->handle($request);

        foreach ($response->headers->getCookies() as $cookie) {
            $this->cookies[$cookie->getName()] = (string) $cookie->getValue();
        }

        $app->terminate($request, $response);

        return $response;
    }

    private function app(AuthenticatorInterface|string $authenticator): StandaloneApp
    {
        $app = StandaloneApp::create(
            projectDir: self::APP,
            authenticator: $authenticator,
            debug: true,
            accessDefault: AccessDefault::RequireLogin,
            environment: 'test',
            logger: $this->logger,
            rateLimit: null,
        );

        $dispatcher = $app->container()->get('event_dispatcher');
        $logger = $app->container()->get(LoggerInterface::class);
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        self::assertInstanceOf(LoggerInterface::class, $logger);

        foreach (self::MOMENTS as $moment => [$event, $priority]) {
            $dispatcher->addListener($event, function (KernelEvent $event) use ($logger, $moment): void {
                $before = $this->session($event->getRequest());
                $logger->info($moment);

                if ($before !== $this->session($event->getRequest())) {
                    $this->changed[] = $moment;
                }
            }, $priority);
        }

        return $app;
    }

    /**
     * @return array{bool, string}
     */
    private function session(Request $request): array
    {
        return $request->hasSession(true) ? [$request->getSession()->isStarted(), $request->getSession()->getId()] : [false, ''];
    }
}
