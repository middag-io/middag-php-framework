<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http;

use Closure;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Contract\RouteMiddlewareInterface;
use Middag\Framework\Http\EventListener\InertiaResponseListener;
use Middag\Framework\Http\Session\FlashedErrors;
use Middag\Framework\Tests\Http\Session\Fixture\AttachSessionListener;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use Middag\Framework\Tests\Http\Support\StandaloneSession;
use Middag\Ui\Form\FormErrors;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * A full page visit says that the server took what the person sent, only when it did:
 * the client leaves the page without asking. In doubt it says nothing.
 *
 * @internal
 */
#[CoversClass(InertiaResponseListener::class)]
final class AcceptedVisitTest extends TestCase
{
    private const string ELSEWHERE = 'https://pay.example/checkout';

    #[Test]
    #[DataProvider('visitsThatWrite')]
    public function theAnswerOfTheActionSaysThatItWasAccepted(string $method, Closure $action): void
    {
        $response = $this->visit($action, method: $method);

        self::assertSame(409, $response->getStatusCode());
        self::assertNotNull($response->headers->get('X-Inertia-Location'));
        self::assertSame('1', $response->headers->get('X-Middag-Accepted'));
    }

    /**
     * @return iterable<string, array{string, Closure}>
     */
    public static function visitsThatWrite(): iterable
    {
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            yield "{$method}, a redirect to another site" => [$method, self::pay(...)];

            yield "{$method}, a location" => [$method, static fn (): Response => self::location(self::ELSEWHERE)];

            yield "{$method}, a location of this site" => [$method, static fn (): Response => self::location('http://localhost/report')];
        }
    }

    #[Test]
    public function aVisitThatOnlyReadsSaysNothing(): void
    {
        self::assertNothingIsSaid($this->visit(self::pay(...), method: 'GET'));
    }

    #[Test]
    public function whatIsNotAnInertiaVisitSaysNothing(): void
    {
        $action = static fn (): Response => self::location(self::ELSEWHERE);

        self::assertNothingIsSaid($this->visit($action, inertia: false));
    }

    /** The browser follows it alone, and the client never asks. */
    #[Test]
    public function aRedirectInsideTheSiteSaysNothing(): void
    {
        $response = $this->visit(static fn (): Response => new RedirectResponse('/tasks', 303));

        self::assertSame(303, $response->getStatusCode());
        self::assertFalse($response->headers->has('X-Middag-Accepted'));
    }

    /** The page is of an old version, and nothing was sent. */
    #[Test]
    public function aNewVersionSaysNothing(): void
    {
        self::assertNothingIsSaid($this->visit(static fn (): Response => new Response('page'), method: 'GET', headers: ['X-Inertia-Version' => 'of-yesterday']));
    }

    #[Test]
    public function aPersonWhoIsNotLoggedInHearsNothing(): void
    {
        $ran = false;
        $action = #[Auth(login: true)] static function () use (&$ran): Response {
            $ran = true;

            return self::pay();
        };

        self::assertNothingIsSaid($this->visit($action, login: true));
        self::assertFalse($ran);
    }

    #[Test]
    #[TestWith(['before'])]
    #[TestWith(['replaces'])]
    #[TestWith(['changes'])]
    public function theAnswerOfARouteMiddlewareSaysNothing(string $how): void
    {
        self::assertNothingIsSaid($this->visit(self::pay(...), middleware: $how));
    }

    #[Test]
    public function aRouteMiddlewareThatLeavesTheAnswerAsItIsChangesNothing(): void
    {
        self::assertSame('1', $this->visit(self::pay(...), middleware: 'nothing')->headers->get('X-Middag-Accepted'));
    }

    #[Test]
    #[TestWith([KernelEvents::CONTROLLER, 10])]
    #[TestWith([KernelEvents::CONTROLLER, 127])]
    #[TestWith([KernelEvents::CONTROLLER, 1024])]
    #[TestWith([KernelEvents::CONTROLLER_ARGUMENTS, 10])]
    public function anActionThatSomebodyChangedSaysNothing(string $event, int $priority): void
    {
        $change = static function (ControllerArgumentsEvent|ControllerEvent $event): void {
            $event->setController(self::pay(...));
        };

        self::assertNothingIsSaid($this->visit(self::pay(...), listeners: [[$event, $change, $priority]]));
    }

    #[Test]
    #[TestWith([30])]
    #[TestWith([10])]
    #[TestWith([-1000])]
    public function anAddressThatSomebodyChangedSaysNothing(int $priority): void
    {
        $change = static function (ResponseEvent $event): void {
            $headers = $event->getResponse()->headers;
            $headers->set($headers->has('Location') ? 'Location' : 'X-Inertia-Location', 'https://login.example/');
        };

        self::assertNothingIsSaid($this->visit(self::pay(...), listeners: [[KernelEvents::RESPONSE, $change, $priority]]));
    }

    /** A limit of tries answers before the action, and so does whatever else stops the request there. */
    #[Test]
    public function aRequestThatIsStoppedBeforeTheActionSaysNothing(): void
    {
        $stop = static fn (RequestEvent $event) => $event->setResponse(self::pay());

        self::assertNothingIsSaid($this->visit(self::pay(...), listeners: [[KernelEvents::REQUEST, $stop, 10]]));
    }

    /** The application may answer an exception with a page of another site. */
    #[Test]
    #[TestWith(['in the action'])]
    #[TestWith(['after the action'])]
    #[TestWith(['before the action'])]
    public function anExceptionSaysNothing(string $when): void
    {
        $fail = static fn (): never => throw new RuntimeException($when);
        $listeners = [[KernelEvents::EXCEPTION, static fn (ExceptionEvent $event) => $event->setResponse(self::pay()), 10]];

        if ($when !== 'in the action') {
            $once = false;
            $listeners[] = [$when === 'after the action' ? KernelEvents::RESPONSE : KernelEvents::CONTROLLER_ARGUMENTS, static function () use (&$once, $fail): void {
                if (!$once) {
                    $once = true;
                    $fail();
                }
            }, 30];
        }

        self::assertNothingIsSaid($this->visit($when === 'in the action' ? $fail : self::pay(...), listeners: $listeners));
    }

    #[Test]
    #[TestWith(['_middag_errors'])]
    #[TestWith(['_acme_errors'])]
    public function anActionThatKeepsErrorsForTheNextPageSaysNothing(string $key): void
    {
        $action = static function (Request $request) use ($key): Response {
            (new FlashedErrors($request->getSession(), $key))->flash(new FormErrors(['title' => 'Write a title.']));

            return self::location('http://localhost/tasks/new');
        };

        self::assertNothingIsSaid($this->visit($action, errorsKey: $key));
    }

    /** The session is not begun only to look for errors. */
    #[Test]
    public function aSessionThatNobodyUsedStaysClosed(): void
    {
        $session = StandaloneSession::session();
        $attach = static fn (RequestEvent $event) => $event->getRequest()->setSession($session);

        self::assertSame('1', $this->visit(self::pay(...), listeners: [[KernelEvents::REQUEST, $attach, 200]])->headers->get('X-Middag-Accepted'));
        self::assertFalse($session->isStarted());
    }

    #[Test]
    public function anActionThatRefusesByItselfSaysSo(): void
    {
        $response = $this->visit(static function (): Response {
            $answer = self::pay();
            $answer->headers->set('X-Middag-Accepted', '0');

            return $answer;
        });

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('0', $response->headers->get('X-Middag-Accepted'));
    }

    /** It hands on the answer of another action, which may be a refusal. */
    #[Test]
    public function theAnswerOfASubRequestSaysNothing(): void
    {
        $kernel = null;
        $action = static function (Request $request) use (&$kernel): Response {
            assert($kernel instanceof HttpKernelInterface);

            return $kernel->handle(Request::create('/inner', 'POST'), HttpKernelInterface::SUB_REQUEST);
        };
        $harness = $this->harness($action)->route('inner', '/inner', self::pay(...), ['POST'])->build();
        $kernel = $harness->kernel();

        self::assertNothingIsSaid($harness->handleRequest(self::request('POST')));
    }

    #[Test]
    public function oneRequestSaysNothingAboutTheNext(): void
    {
        $answer = null;
        $harness = $this->harness(static function (Request $request) use (&$answer): Response {
            return $answer ??= self::location(self::ELSEWHERE);
        })->build();

        self::assertSame('1', $harness->handleRequest(self::request('POST'))->headers->get('X-Middag-Accepted'));
        $answer = null;
        self::assertNothingIsSaid($harness->handleRequest(self::request('GET')));
    }

    private static function assertNothingIsSaid(Response $response): void
    {
        self::assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        self::assertNotNull($response->headers->get('X-Inertia-Location'));
        self::assertFalse($response->headers->has('X-Middag-Accepted'));
    }

    private static function pay(): RedirectResponse
    {
        return new RedirectResponse(self::ELSEWHERE);
    }

    private static function location(string $address): Response
    {
        return new Response('', 409, ['X-Inertia-Location' => $address]);
    }

    private static function request(string $method, array $headers = []): Request
    {
        $request = Request::create('http://localhost/tasks', $method);
        $request->headers->add($headers + ['X-Inertia' => 'true']);

        return $request;
    }

    /**
     * @param array<string, string>             $headers
     * @param list<array{string, Closure, int}> $listeners
     */
    private function visit(Closure $action, string $method = 'POST', array $headers = [], bool $inertia = true, bool $login = false, ?string $middleware = null, array $listeners = [], string $errorsKey = FlashedErrors::DEFAULT_KEY): Response
    {
        $harness = $this->harness($action, $middleware)->configure(static function (ContainerBuilder $container) use ($errorsKey): void {
            $container->setParameter('middag.session.errors_key', $errorsKey);
        });

        if ($login) {
            $harness->authenticator(StandaloneSession::authenticator());
        }

        $dispatcher = $harness->build()->container()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        foreach ($listeners as [$event, $listener, $priority]) {
            $dispatcher->addListener($event, $listener, $priority);
        }

        $request = self::request($method, $headers);

        if (!$inertia) {
            $request->headers->remove('X-Inertia');
        }

        return $harness->handleRequest($request);
    }

    private function harness(Closure $action, ?string $middleware = null): KernelHarness
    {
        $defaults = $middleware === null ? [] : ['_middleware' => ['test.middleware']];
        $harness = KernelHarness::create()->route('tasks', '/tasks', $action, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], $defaults);
        $harness->service('test.session', new AttachSessionListener(StandaloneSession::session()));

        return $harness->configure(static function (ContainerBuilder $container) use ($middleware): void {
            AttachSessionListener::tag($container, 'test.session');

            if ($middleware !== null) {
                $container->register('test.middleware', AnsweringMiddleware::class)->setArguments([$middleware])->addTag('middag.route_middleware');
            }
        });
    }
}

/**
 * @internal
 */
final readonly class AnsweringMiddleware implements RouteMiddlewareInterface
{
    public function __construct(private string $how) {}

    public function before(Request $request): ?Response
    {
        return $this->how === 'before' ? new RedirectResponse('https://login.example/') : null;
    }

    public function after(Request $request, Response $response): Response
    {
        if ($this->how === 'changes') {
            $response->headers->set('Location', 'https://login.example/');
        }

        return $this->how === 'replaces' ? new RedirectResponse('https://login.example/') : $response;
    }
}
