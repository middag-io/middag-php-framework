<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\EventListener;

use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\EventListener\RouteAccessListener;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Security\AccessRequirementReader;
use Middag\Framework\Http\Security\Contract\HostLoginPolicyInterface;
use Middag\Framework\Http\Security\CsrfTokenVerifierInterface;
use Middag\Framework\Http\Security\TargetPath;
use Middag\Framework\Tests\Http\Fixture\AccessMatrixController;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use Middag\Framework\Tests\Http\Support\StubAuthenticator;
use Middag\Framework\Tests\Http\Support\StubCapabilityChecker;
use Middag\Framework\Tests\Http\Support\StubCsrfVerifier;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The listener turns the outcome of the gate into an answer: a login
 * redirect, a 409 for Inertia, a 401 with a challenge, or a 403.
 *
 * @internal
 */
#[CoversClass(RouteAccessListener::class)]
final class RouteAccessListenerTest extends TestCase
{
    #[Test]
    public function subscribesToKernelControllerAtPriority128(): void
    {
        $attributes = (new ReflectionMethod(RouteAccessListener::class, '__invoke'))->getAttributes(AsEventListener::class);

        self::assertCount(1, $attributes);
        $listener = $attributes[0]->newInstance();
        self::assertSame(KernelEvents::CONTROLLER, $listener->event);
        self::assertSame(128, $listener->priority);
    }

    #[Test]
    public function anUndeclaredRouteRequiresLoginWithAnAuthenticator(): void
    {
        $response = $this->send('undeclared', authenticator: new StubAuthenticator(false), headers: ['Accept' => 'application/json']);
        self::assertSame(401, $response->getStatusCode());

        $response = $this->send('undeclared', authenticator: new StubAuthenticator(true), headers: ['Accept' => 'application/json']);
        self::assertSame(200, $response->getStatusCode());
    }

    #[Test]
    public function anUndeclaredRouteIsPublicWithoutAnAuthenticator(): void
    {
        self::assertSame(200, $this->send('undeclared')->getStatusCode());
    }

    #[Test]
    public function aMissingAuthenticatorAnswers401AndNeverGrants(): void
    {
        foreach ([['Accept', 'application/json'], ['Accept', 'text/html'], ['X-Inertia', 'true']] as [$header, $value]) {
            $response = $this->send('login', headers: [$header => $value]);

            self::assertSame(401, $response->getStatusCode(), $header . ': ' . $value);
            self::assertSame('', $response->getHeaderLine('Location'), 'never a redirect');
            self::assertStringNotContainsString('"area":"login"', (string) $response->getBody());
        }
    }

    #[Test]
    public function the401CarriesTheChallenge(): void
    {
        $json = $this->send('login', authenticator: new StubAuthenticator(false), headers: ['Accept' => 'application/json']);
        self::assertSame(401, $json->getStatusCode());
        self::assertSame('Session', $json->getHeaderLine('WWW-Authenticate'));

        $noAuthenticator = $this->send('login', headers: ['Accept' => 'application/json']);
        self::assertSame('Session', $noAuthenticator->getHeaderLine('WWW-Authenticate'));

        $token = $this->send(
            'login',
            authenticator: new StubAuthenticator(false),
            headers: ['Accept' => 'application/json'],
            configure: static fn (ContainerBuilder $container) => $container->setParameter('middag.auth_challenge', 'Bearer realm="api"'),
        );
        self::assertSame('Bearer realm="api"', $token->getHeaderLine('WWW-Authenticate'));
    }

    #[Test]
    public function aProgramThatHasNotSignedInReceives401AndNeverTheLoginPage(): void
    {
        foreach ([['Accept', 'application/problem+json'], ['Content-Type', 'application/json'], ['Accept', 'application/json']] as [$header, $value]) {
            $response = $this->send('login', authenticator: new StubAuthenticator(false), headers: [$header => $value]);

            self::assertSame(401, $response->getStatusCode(), $header . ': ' . $value);
            self::assertSame('', $response->getHeaderLine('Location'));
        }
    }

    #[Test]
    public function whoIsSignedInAndMayNotIsRefusedAndNotAskedToSignIn(): void
    {
        $response = $this->send('capability', authenticator: new StubAuthenticator(true), checker: new StubCapabilityChecker([]), headers: ['Content-Type' => 'application/json']);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('', $response->getHeaderLine('Location'));
        self::assertSame('forbidden', json_decode((string) $response->getBody(), true)['error'] ?? null);
    }

    #[Test]
    public function theLoginRedirectIs303UnderTheBasePath(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $request = Request::create('/plugin/index.php/login-action', 'GET', server: [
            'SCRIPT_NAME' => '/plugin/index.php',
            'SCRIPT_FILENAME' => '/var/www/plugin/index.php',
            'PHP_SELF' => '/plugin/index.php/login-action',
        ]);
        $request->setSession($session);

        $response = $this->harness('login', new StubAuthenticator(false))->handleRequest($request);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/plugin/index.php/login', $response->headers->get('Location'));
        self::assertSame('/plugin/index.php/login-action', TargetPath::peek($session), 'the page the visitor asked for is kept in the session');
    }

    #[Test]
    public function aBrowserRefusalSavesTheTargetPathWhenTheRequestHasASession(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $request = Request::create('/login-action?tab=2', 'GET');
        $request->setSession($session);

        $response = $this->harness('login', new StubAuthenticator(false))->handleRequest($request);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/login-action?tab=2', $session->get(TargetPath::KEY), 'the refused page is saved under the documented key');

        // A request without a session is still refused, and nothing is saved.
        $bare = $this->harness('login', new StubAuthenticator(false))->handleRequest(Request::create('/login-action', 'GET'));
        self::assertSame(303, $bare->getStatusCode());
    }

    #[Test]
    public function aLoginUrlWithASchemeAndHostIsUsedAsGiven(): void
    {
        $response = $this->send('login', authenticator: new StubAuthenticator(false, 'https://moodle.example/login/index.php'));

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('https://moodle.example/login/index.php', $response->getHeaderLine('Location'));
    }

    #[Test]
    public function anInertiaVisitGetsA409WithTheLoginUrl(): void
    {
        $response = $this->send('login', authenticator: new StubAuthenticator(false), headers: ['X-Inertia' => 'true']);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('/login', $response->getHeaderLine('X-Inertia-Location'));
    }

    #[Test]
    public function aCapabilityRefusalIsA403WithTheForbiddenCode(): void
    {
        foreach ([['Accept', 'application/json'], ['Accept', 'text/html'], ['X-Inertia', 'true']] as [$header, $value]) {
            $response = $this->send('capability', authenticator: new StubAuthenticator(true), checker: new StubCapabilityChecker([]), headers: [$header => $value]);

            self::assertSame(403, $response->getStatusCode(), $header . ': ' . $value);
            self::assertSame('', $response->getHeaderLine('Location'));
        }

        $json = $this->send('capability', authenticator: new StubAuthenticator(true), checker: new StubCapabilityChecker([]), headers: ['Accept' => 'application/json']);
        self::assertSame('forbidden', json_decode((string) $json->getBody(), true)['error'] ?? null);
    }

    #[Test]
    public function aCsrfRefusalIsA403WithTheCsrfTokenMismatchCode(): void
    {
        foreach ([['Accept', 'application/json'], ['Accept', 'text/html'], ['X-Inertia', 'true']] as [$header, $value]) {
            $request = Request::create('/login-action', 'POST');
            $request->headers->set($header, $value);

            $response = $this->harness('login', new StubAuthenticator(true), configure: static function (ContainerBuilder $container): void {
                $container->register(CsrfTokenVerifierInterface::class, StubCsrfVerifier::class)->setArguments([false]);
            })->handleRequest($request);

            self::assertSame(403, $response->getStatusCode(), $header . ': ' . $value);
            self::assertSame('', $response->headers->get('Location', ''), 'never a redirect');
        }

        $request = Request::create('/login-action', 'POST');
        $request->headers->set('Accept', 'application/json');

        $json = $this->harness('login', new StubAuthenticator(true), configure: static function (ContainerBuilder $container): void {
            $container->register(CsrfTokenVerifierInterface::class, StubCsrfVerifier::class)->setArguments([false]);
        })->handleRequest($request);

        self::assertSame('csrf_token_mismatch', json_decode((string) $json->getContent(), true)['error'] ?? null);
    }

    #[Test]
    public function aMissingCheckerAndAThrowingCheckerAreA403NeverA200OrA500(): void
    {
        $missing = $this->send('capability', authenticator: new StubAuthenticator(true), headers: ['Accept' => 'application/json'], withoutChecker: true);
        self::assertSame(403, $missing->getStatusCode());

        $throwing = new class implements CapabilityCheckerInterface {
            public function isGranted(CapabilityRequirement $requirement): bool
            {
                throw new RuntimeException('host failed');
            }
        };
        $response = $this->send('capability', authenticator: new StubAuthenticator(true), checker: $throwing, headers: ['Accept' => 'application/json']);
        self::assertSame(403, $response->getStatusCode());
    }

    #[Test]
    public function theGateAppliesToSubRequests(): void
    {
        $harness = $this->harness('login', new StubAuthenticator(false));
        $request = Request::create('/login-action', 'GET', server: ['HTTP_ACCEPT' => 'application/json']);

        $response = $harness->kernel()->handle($request, HttpKernelInterface::SUB_REQUEST, true);

        self::assertSame(401, $response->getStatusCode());
        self::assertStringNotContainsString('"area":"login"', (string) $response->getContent());
    }

    #[Test]
    public function receivesPortsByConstructorAndNeverReadsTheContainer(): void
    {
        $constructor = (new ReflectionClass(RouteAccessListener::class))->getConstructor();
        self::assertInstanceOf(ReflectionMethod::class, $constructor);

        $types = [];

        foreach ($constructor->getParameters() as $parameter) {
            $type = $parameter->getType();
            self::assertInstanceOf(ReflectionNamedType::class, $type);
            $types[] = $type->getName();
        }

        self::assertSame([AccessGate::class, AccessRequirementReader::class, AuthenticatorInterface::class, 'string', LoggerInterface::class, HostLoginPolicyInterface::class], $types);
        self::assertNotContains(ContainerInterface::class, $types);

        // The container never reaches the listener: no property holds one.
        foreach ((new ReflectionClass(RouteAccessListener::class))->getProperties() as $property) {
            self::assertStringNotContainsString('Container', (string) $property->getType());
        }

        // The ports are optional references, which keep a private service alive.
        $container = new ContainerBuilder();
        HttpKernelFactory::register($container);
        $gate = $container->getDefinition(HttpKernelFactory::ACCESS_GATE_ID);
        $listener = $container->getDefinition('middag.listener.route_access');

        foreach ([$gate->getArgument('$authenticator'), $gate->getArgument('$capabilities'), $listener->getArgument(2)] as $argument) {
            self::assertInstanceOf(Reference::class, $argument);
            self::assertSame(ContainerBuilder::NULL_ON_INVALID_REFERENCE, $argument->getInvalidBehavior());
        }
    }

    /**
     * @param array<string, string>                  $headers
     * @param null|callable(ContainerBuilder): mixed $configure
     */
    private function send(string $action, ?AuthenticatorInterface $authenticator = null, ?CapabilityCheckerInterface $checker = null, array $headers = [], ?callable $configure = null, bool $withoutChecker = false): ResponseInterface
    {
        $request = new ServerRequest('GET', '/' . $action . '-action');

        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $this->harness($action, $authenticator, $checker, $configure, $withoutChecker)->handle($request);
    }

    /**
     * @param null|callable(ContainerBuilder): mixed $configure
     */
    private function harness(string $action, ?AuthenticatorInterface $authenticator = null, ?CapabilityCheckerInterface $checker = null, ?callable $configure = null, bool $withoutChecker = false): KernelHarness
    {
        $harness = KernelHarness::create()
            ->controller(AccessMatrixController::class)
            ->route($action, '/' . $action . '-action', [AccessMatrixController::class, $action]);

        if ($authenticator instanceof AuthenticatorInterface) {
            $harness->service(AuthenticatorInterface::class, $authenticator);
        }

        if ($checker instanceof CapabilityCheckerInterface) {
            $harness->service(CapabilityCheckerInterface::class, $checker);
        } elseif (!$withoutChecker) {
            $harness->service(CapabilityCheckerInterface::class, new StubCapabilityChecker());
        }

        // A test that binds no authenticator, or asks for no checker, has the
        // runtime refusal of the missing port as its subject: the boot check,
        // which refuses that composition, is off for it.
        if (!$authenticator instanceof AuthenticatorInterface || $withoutChecker) {
            $harness->withoutAccessBootCheck();
        }

        if (null !== $configure) {
            $harness->configure(static function (ContainerBuilder $container) use ($configure): void {
                $configure($container);
            });
        }

        return $harness->build();
    }
}
