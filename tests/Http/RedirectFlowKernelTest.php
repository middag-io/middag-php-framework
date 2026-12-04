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

use Middag\Framework\Exception\MiddagValidationException;
use Middag\Framework\Http\EventListener\ExceptionRenderListener;
use Middag\Framework\Http\EventListener\InertiaResponseListener;
use Middag\Framework\Http\Session\FlashedErrors;
use Middag\Framework\Tests\Http\Session\Fixture\AttachSessionListener;
use Middag\Framework\Tests\Http\Support\ContainerKernel;
use Middag\Framework\Translation\MessageWithDefault;
use Middag\Framework\Translation\TranslationProbeInterface;
use Middag\Ui\Form\FormErrorBags;
use Middag\Ui\Form\FormErrors;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * 301/302→303 enforcement and validation post-redirect-get at the
 * kernel boundary.
 *
 * @internal
 */
#[CoversClass(InertiaResponseListener::class)]
#[CoversClass(ExceptionRenderListener::class)]
final class RedirectFlowKernelTest extends TestCase
{
    /**
     * FW-006 / FW-001: the 303 is for PUT, PATCH and DELETE only; a redirect
     * after a POST keeps its status (see {@see self::aRedirectAfterAnInertiaPostKeepsItsStatus()}).
     */
    #[Test]
    #[DataProvider('methodsThatNeedA303')]
    public function inertiaRedirectAfterUnsafeMethodIsUpgradedTo303(string $method): void
    {
        $routes = new RouteCollection();
        $routes->add('store', (new Route(
            '/tasks',
            ['_controller' => fn (): RedirectResponse => new RedirectResponse('/tasks', 302)],
        ))->setMethods([$method]));

        $response = $this->kernel($routes)->handle(
            (new ServerRequest($method, '/tasks'))->withHeader('X-Inertia', 'true'),
        );

        $this->assertSame(303, $response->getStatusCode());
    }

    #[Test]
    #[DataProvider('methodsThatNeedA303')]
    public function inertiaPermanentRedirectAfterUnsafeMethodIsUpgradedTo303(string $method): void
    {
        // A 301 after a mutation is cacheable and would replay the unsafe
        // method; the kernel promotes it to 303 like a 302.
        $routes = new RouteCollection();
        $routes->add('store', (new Route(
            '/tasks',
            ['_controller' => fn (): RedirectResponse => new RedirectResponse('/tasks', 301)],
        ))->setMethods([$method]));

        $response = $this->kernel($routes)->handle(
            (new ServerRequest($method, '/tasks'))->withHeader('X-Inertia', 'true'),
        );

        $this->assertSame(303, $response->getStatusCode());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function methodsThatNeedA303(): iterable
    {
        yield 'PUT' => ['PUT'];

        yield 'PATCH' => ['PATCH'];

        yield 'DELETE' => ['DELETE'];
    }

    #[Test]
    #[DataProvider('redirectStatuses')]
    public function aRedirectAfterAnInertiaPostKeepsItsStatus(int $status): void
    {
        $routes = new RouteCollection();
        $routes->add('store', (new Route(
            '/tasks',
            ['_controller' => fn (): RedirectResponse => new RedirectResponse('/tasks', $status)],
        ))->setMethods(['POST']));

        $response = $this->kernel($routes)->handle(
            (new ServerRequest('POST', '/tasks'))->withHeader('X-Inertia', 'true'),
        );

        $this->assertSame($status, $response->getStatusCode());
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function redirectStatuses(): iterable
    {
        yield '302' => [302];

        yield '301' => [301];
    }

    #[Test]
    public function nonInertiaRedirectKeepsItsStatus(): void
    {
        $routes = new RouteCollection();
        $routes->add('store', (new Route(
            '/tasks',
            ['_controller' => fn (): RedirectResponse => new RedirectResponse('/tasks', 302)],
        ))->setMethods(['POST']));

        $response = $this->kernel($routes)->handle(new ServerRequest('POST', '/tasks'));

        $this->assertSame(302, $response->getStatusCode());
    }

    #[Test]
    public function validationOnBrowserRequestFlashesErrorsAndRedirectsBack(): void
    {
        $session = new Session(new MockArraySessionStorage());

        $routes = new RouteCollection();
        $routes->add('store', (new Route('/tasks', ['_controller' => static function (): never {
            throw new MiddagValidationException('Validation failed', ['title' => 'Title is required']);
        }]))->setMethods(['POST']));

        $response = $this->kernel($routes, $session)->handle(
            (new ServerRequest('POST', 'http://localhost/tasks'))->withHeader('Referer', 'http://localhost/tasks/create'),
        );

        $this->assertSame(303, $response->getStatusCode());
        $this->assertSame('/tasks/create', $response->getHeaderLine('Location'));
        $errors = (new FlashedErrors($session))->pull();
        $this->assertInstanceOf(FormErrors::class, $errors);
        $this->assertSame('{"title":"Title is required"}', json_encode($errors, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function validationWithNoErrorsFlashesAnEmptyMapAndRedirectsBack(): void
    {
        $session = new Session(new MockArraySessionStorage());

        $routes = new RouteCollection();
        $routes->add('store', (new Route('/tasks', ['_controller' => static function (): never {
            throw new MiddagValidationException('Validation failed');
        }]))->setMethods(['POST']));

        $response = $this->kernel($routes, $session)->handle(
            (new ServerRequest('POST', 'http://localhost/tasks'))->withHeader('Referer', 'http://localhost/tasks/create'),
        );

        $this->assertSame(303, $response->getStatusCode());
        $this->assertSame('{}', json_encode((new FlashedErrors($session))->pull(), JSON_THROW_ON_ERROR));
        $this->assertSame(['error' => ['Validation failed']], $session->getFlashBag()->all());
    }

    #[Test]
    public function validationNestsErrorsUnderTheRequestedInertiaErrorBag(): void
    {
        $session = new Session(new MockArraySessionStorage());

        $routes = new RouteCollection();
        $routes->add('store', (new Route('/tasks', ['_controller' => static function (): never {
            throw new MiddagValidationException('Validation failed', ['title' => 'Title is required']);
        }]))->setMethods(['POST']));

        $response = $this->kernel($routes, $session)->handle(
            (new ServerRequest('POST', 'http://localhost/tasks'))
                ->withHeader('Referer', 'http://localhost/tasks/create')
                ->withHeader('X-Inertia-Error-Bag', 'createTask'),
        );

        $this->assertSame(303, $response->getStatusCode());
        // useForm('createTask') reads its own scoped errors.
        $errors = (new FlashedErrors($session))->pull();
        $this->assertInstanceOf(FormErrorBags::class, $errors);
        $this->assertSame('{"createTask":{"title":"Title is required"}}', json_encode($errors, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function jsonValidationNestsErrorsUnderTheRequestedInertiaErrorBag(): void
    {
        // Real Inertia XHRs are classified as JSON, so they hit the 422 branch —
        // the error bag must nest there too, not only on the flash/303 path.
        $routes = new RouteCollection();
        $routes->add('store', (new Route('/tasks', ['_controller' => static function (): never {
            throw new MiddagValidationException('Validation failed', ['title' => 'Title is required']);
        }]))->setMethods(['POST']));

        $response = $this->kernel($routes)->handle(
            (new ServerRequest('POST', '/tasks'))
                ->withHeader('Accept', 'application/json')
                ->withHeader('X-Inertia-Error-Bag', 'createTask'),
        );

        $this->assertSame(422, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        $this->assertSame(['createTask' => ['title' => 'Title is required']], $body['errors']);
    }

    #[Test]
    public function validationStillReturns422ForJsonClients(): void
    {
        $session = new Session(new MockArraySessionStorage());

        $routes = new RouteCollection();
        $routes->add('store', (new Route('/tasks', ['_controller' => static function (): never {
            throw new MiddagValidationException('Validation failed', ['title' => 'Title is required']);
        }]))->setMethods(['POST']));

        $response = $this->kernel($routes, $session)->handle(
            (new ServerRequest('POST', '/tasks'))->withHeader('Accept', 'application/json'),
        );

        $this->assertSame(422, $response->getStatusCode());
    }

    #[Test]
    public function validationErrorsSerialiseToMessageKeyDomainParams(): void
    {
        $routes = new RouteCollection();
        $routes->add('store', (new Route('/tasks', ['_controller' => static function (): never {
            throw new MiddagValidationException('Validation failed', [
                'title' => new MessageWithDefault('validation.not_blank', 'validators', [], 'This value should not be blank.'),
            ]);
        }]))->setMethods(['POST']));

        $response = $this->kernel($routes)->handle(
            (new ServerRequest('POST', '/tasks'))->withHeader('Accept', 'application/json'),
        );

        $this->assertSame(422, $response->getStatusCode());
        $payload = json_decode((string) $response->getBody(), true);

        $this->assertSame('validation_failed', $payload['error']);
        $first = $payload['errors']['title'];
        $this->assertArrayHasKey('message', $first);
        $this->assertArrayHasKey('key', $first);
        $this->assertSame('validators', $first['domain']);
        // params, if present, is an object; empty params are omitted.
        $this->assertArrayNotHasKey('params', $first);
        $this->assertStringStartsWith('validation.', $first['key']);
    }

    #[Test]
    public function validationErrorParamsEncodeAsAJsonObject(): void
    {
        $routes = new RouteCollection();
        $routes->add('store', (new Route('/tasks', ['_controller' => static function (): never {
            throw new MiddagValidationException('Validation failed', [
                'tags' => [new MessageWithDefault('validation.count_max', 'validators', ['limit' => 3], 'Too many tags.')],
            ]);
        }]))->setMethods(['POST']));

        $response = $this->kernel($routes)->handle(
            (new ServerRequest('POST', '/tasks'))->withHeader('Accept', 'application/json'),
        );

        $this->assertSame(422, $response->getStatusCode());
        $payload = json_decode((string) $response->getBody(), false, 512, JSON_THROW_ON_ERROR);
        $this->assertIsObject($payload);

        $entry = $payload->errors->tags[0];
        $this->assertInstanceOf(stdClass::class, $entry->params);
        $this->assertSame(3, $entry->params->limit);
    }

    #[Test]
    public function translatorBoundInContainerResolvesTheMessage(): void
    {
        $translator = new class implements TranslatorInterface, TranslationProbeInterface {
            public function trans(?string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                return 'PT:' . $id;
            }

            public function getLocale(): string
            {
                return 'en';
            }

            public function has(string $id, ?string $domain = null, ?string $locale = null): bool
            {
                return true;
            }
        };

        $routes = new RouteCollection();
        $routes->add('store', (new Route('/tasks', ['_controller' => static function (): never {
            throw new MiddagValidationException('Validation failed', [
                'title' => new MessageWithDefault('validation.not_blank', 'validators', [], 'This value should not be blank.'),
            ]);
        }]))->setMethods(['POST']));

        $response = $this->kernel($routes, null, $translator)->handle(
            (new ServerRequest('POST', '/tasks'))->withHeader('Accept', 'application/json'),
        );

        $this->assertSame(422, $response->getStatusCode());
        $payload = json_decode((string) $response->getBody(), true);
        $first = $payload['errors']['title'];
        $this->assertSame('PT:validation.not_blank', $first['message']);
    }

    private function kernel(RouteCollection $routes, ?Session $session = null, ?TranslatorInterface $translator = null): ContainerKernel
    {
        $instances = [];
        $configure = null;

        if ($session instanceof Session) {
            $instances['test.attach_session'] = new AttachSessionListener($session);
            $configure = static fn (ContainerBuilder $container) => AttachSessionListener::tag($container, 'test.attach_session');
        }

        if ($translator instanceof TranslatorInterface) {
            $instances[TranslatorInterface::class] = $translator;
        }

        return ContainerKernel::build($routes, configure: $configure, instances: $instances);
    }
}
