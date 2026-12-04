<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Controller;

use Middag\Framework\Exception\MiddagValidationException;
use Middag\Framework\Http\Contract\ExceptionRendererInterface;
use Middag\Framework\Http\Controller\AbstractController;
use Middag\Framework\Http\EventListener\ExceptionRenderListener;
use Middag\Framework\Http\Security\RefererTarget;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Throwable;

/**
 * `redirectBack()` and the redirect after a failed validation follow the
 * `Referer` only when it is absolute and has the scheme, host and port of the
 * request, and only its local path and query: one rule, in one class.
 *
 * @internal
 */
#[CoversClass(RefererTarget::class)]
#[CoversClass(AbstractController::class)]
#[CoversClass(ExceptionRenderListener::class)]
final class OpenRedirectRefererTest extends TestCase
{
    private const string ORIGIN = 'https://app.example';

    #[Test]
    public function aSameOriginRefererIsFollowedByPathAndQuery(): void
    {
        self::assertSame('/tasks/create?step=2', $this->back(self::ORIGIN . '/tasks/create?step=2#frag'));
        self::assertSame('/', $this->back(self::ORIGIN));
        self::assertSame('/tasks', $this->back('HTTPS://APP.EXAMPLE:443/tasks'), 'scheme and host compare without case, a default port is the same port');
    }

    #[Test]
    public function aForeignRefererGoesToTheFallback(): void
    {
        self::assertSame('/fallback', $this->back('https://evil.example/tasks'));
        self::assertSame('/fallback', $this->back('https://app.example.evil.example/tasks'));
        self::assertSame('/fallback', $this->back('https://app.example@evil.example/tasks'));
    }

    #[Test]
    public function aSameHostRefererWithADoubleSlashPathGoesToTheFallback(): void
    {
        self::assertSame('/fallback', $this->back(self::ORIGIN . '//evil.example/tasks'));
    }

    #[Test]
    public function aRelativeRefererGoesToTheFallback(): void
    {
        self::assertSame('/fallback', $this->back('/tasks/create'));
        self::assertSame('/fallback', $this->back('tasks/create'));
    }

    #[Test]
    #[DataProvider('hostileForms')]
    public function aHostileRefererGoesToTheFallback(string $referer): void
    {
        self::assertSame('/fallback', $this->back($referer));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function hostileForms(): iterable
    {
        yield 'backslash after the slash' => [self::ORIGIN . '/\evil.example'];

        yield 'double backslash' => ['\\\evil.example'];

        yield 'https without a host' => ['https:evil.example'];

        yield 'javascript scheme' => ['javascript:alert(1)'];

        yield 'data scheme' => ['data:text/html,x'];

        yield 'carriage return and line feed' => [self::ORIGIN . "/tasks\r\nSet-Cookie: a=b"];

        yield 'encoded carriage return and line feed' => [self::ORIGIN . '/tasks%0d%0aSet-Cookie:%20a=b'];

        yield 'tab' => [self::ORIGIN . "/tasks\tmore"];

        yield 'null byte' => [self::ORIGIN . "/tasks\0"];

        yield 'other port' => ['https://app.example:8443/tasks'];

        yield 'other scheme' => ['http://app.example/tasks'];

        yield 'empty' => [''];
    }

    #[Test]
    public function aMissingRefererGoesToTheFallback(): void
    {
        $controller = new RedirectBackController();
        $controller->setRequest(Request::create(self::ORIGIN . '/tasks', 'POST'));

        self::assertSame('/fallback', $controller->back(fallback: '/fallback')->getTargetUrl());
        self::assertSame('/', $controller->back()->getTargetUrl());
    }

    #[Test]
    public function theStatusIsA303ByDefaultAndCanBeChosen(): void
    {
        $controller = new RedirectBackController();
        $controller->setRequest($this->request(self::ORIGIN . '/tasks'));

        self::assertSame(303, $controller->back()->getStatusCode());
        self::assertSame(302, $controller->back(302)->getStatusCode());
    }

    #[Test]
    public function theValidationRedirectUsesTheSameRule(): void
    {
        $referers = [
            self::ORIGIN . '/tasks/create' => '/tasks/create',
            'https://evil.example/tasks' => '/',
            self::ORIGIN . '//evil.example' => '/',
            '/tasks/create' => '/',
            self::ORIGIN . '/tasks%0d%0aX:%20y' => '/',
            'https://app.example:8443/tasks' => '/',
        ];

        foreach ($referers as $referer => $expected) {
            self::assertSame($expected, $this->validationTarget((string) $referer), $referer);
            self::assertSame($expected, $this->back((string) $referer, '/'), $referer . ' through redirectBack');
        }
    }

    private function back(string $referer, string $fallback = '/fallback'): string
    {
        $controller = new RedirectBackController();
        $controller->setRequest($this->request($referer));

        return $controller->back(fallback: $fallback)->getTargetUrl();
    }

    private function validationTarget(string $referer): string
    {
        $listener = new ExceptionRenderListener($this->renderer());
        $kernel = new HttpKernel(new EventDispatcher(), new ControllerResolver(), null, new ArgumentResolver());
        $request = $this->request($referer);
        $request->setSession(new Session(new MockArraySessionStorage()));

        $event = new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new MiddagValidationException('Invalid', ['title' => 'Required']));
        $listener($event);

        $response = $event->getResponse();
        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame(303, $response->getStatusCode());

        return $response->getTargetUrl();
    }

    private function request(string $referer): Request
    {
        return Request::create(self::ORIGIN . '/tasks', 'POST', server: ['HTTP_REFERER' => $referer]);
    }

    private function renderer(): ExceptionRendererInterface
    {
        return new class implements ExceptionRendererInterface {
            public function render(Throwable $throwable, Request $request, int $statusCode, string $errorCode, string $message, bool $isJson): Response
            {
                return new Response($message, $statusCode);
            }
        };
    }
}

/**
 * @internal
 */
final class RedirectBackController extends AbstractController
{
    public function back(int $status = 303, string $fallback = '/'): RedirectResponse
    {
        return $this->redirectBack($status, $fallback);
    }
}
