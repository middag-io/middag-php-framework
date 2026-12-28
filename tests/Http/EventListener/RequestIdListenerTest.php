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

use Middag\Framework\Http\EventListener\RequestIdListener;
use Middag\Framework\Observability\RequestId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * @internal
 */
#[CoversClass(RequestIdListener::class)]
final class RequestIdListenerTest extends TestCase
{
    private RequestId $id;

    protected function setUp(): void
    {
        $this->id = new RequestId();
    }

    protected function tearDown(): void
    {
        Request::setTrustedProxies([], -1);
    }

    #[Test]
    public function eachRequestHasAnIdOfOursAndTheAnswerBringsIt(): void
    {
        $listener = new RequestIdListener($this->id);
        $first = $this->begin($listener, Request::create('/'));
        $second = $this->begin($listener, Request::create('/'));

        self::assertNotSame($first, $second);
        self::assertSame($second, $this->answer($listener, new Response())->headers->get('X-Request-Id'));
    }

    #[Test]
    public function aSubRequestKeepsTheIdOfTheRequest(): void
    {
        $listener = new RequestIdListener($this->id);
        $id = $this->begin($listener, Request::create('/'));

        self::assertSame($id, $this->begin($listener, Request::create('/part'), HttpKernelInterface::SUB_REQUEST));
        self::assertFalse($this->answer($listener, new Response(), HttpKernelInterface::SUB_REQUEST)->headers->has('X-Request-Id'));
    }

    #[Test]
    public function theIdOfBeforeIsBackAfterTheRequest(): void
    {
        $this->id->set('job-1');
        $listener = new RequestIdListener($this->id);
        $request = Request::create('/');

        self::assertNotSame('job-1', $this->begin($listener, $request));

        $listener->end(new TerminateEvent($this->createStub(HttpKernelInterface::class), $request, new Response()));
        self::assertSame('job-1', $this->id->current());
    }

    #[Test]
    public function aStepThatReplacesTheAnswerDoesNotLoseTheIdAndTheOneOfTheApplicationStays(): void
    {
        $listener = new RequestIdListener($this->id);
        $id = $this->begin($listener, Request::create('/'));
        $event = new ResponseEvent($this->createStub(HttpKernelInterface::class), Request::create('/'), HttpKernelInterface::MAIN_REQUEST, new Response());

        $listener->answerAgain($event);
        self::assertSame($id, $event->getResponse()->headers->get('X-Request-Id'));

        $event->getResponse()->headers->set('X-Request-Id', 'own');
        $listener->answerAgain($event);
        self::assertSame('own', $event->getResponse()->headers->get('X-Request-Id'));
    }

    /**
     * @param list<string> $trusted
     */
    #[Test]
    #[DataProvider('callers')]
    public function theIdFromOutsideIsKeptBesideOursOnlyFromATrustedCaller(array $trusted, string $sent, ?string $expected): void
    {
        $id = $this->begin(new RequestIdListener($this->id, $trusted), Request::create('/', server: ['REMOTE_ADDR' => '203.0.113.7', 'HTTP_X_REQUEST_ID' => $sent]));

        self::assertNotSame($sent, $id);
        self::assertSame($expected, $this->id->external());
    }

    /**
     * @return iterable<string, array{list<string>, string, null|string}>
     */
    public static function callers(): iterable
    {
        yield 'nobody is trusted by default' => [[], 'x-9', null];

        yield 'a stranger' => [['198.51.100.0/24'], 'x-9', null];

        yield 'a trusted caller' => [['203.0.113.0/24'], 'x-9', 'x-9'];

        yield 'a trusted caller that writes a second line' => [['203.0.113.7'], "x\n{\"level\":\"error\"}", null];

        yield 'a trusted caller with an id too long' => [['203.0.113.7'], str_repeat('a', 65), null];
    }

    #[Test]
    public function theCallerBehindATrustedProxyIsTheOneThatCounts(): void
    {
        Request::setTrustedProxies(['203.0.113.7'], Request::HEADER_X_FORWARDED_FOR);
        $listener = new RequestIdListener($this->id, ['198.51.100.9']);

        $this->begin($listener, Request::create('/', server: ['REMOTE_ADDR' => '203.0.113.7', 'HTTP_X_FORWARDED_FOR' => '198.51.100.9', 'HTTP_X_REQUEST_ID' => 'x-9']));
        self::assertSame('x-9', $this->id->external());

        $this->begin($listener, Request::create('/', server: ['REMOTE_ADDR' => '203.0.113.7', 'HTTP_X_FORWARDED_FOR' => '192.0.2.1', 'HTTP_X_REQUEST_ID' => 'x-9']));
        self::assertNull($this->id->external());
    }

    private function begin(RequestIdListener $listener, Request $request, int $type = HttpKernelInterface::MAIN_REQUEST): ?string
    {
        $listener->begin(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, $type));

        return $this->id->current();
    }

    private function answer(RequestIdListener $listener, Response $response, int $type = HttpKernelInterface::MAIN_REQUEST): Response
    {
        $listener->answer(new ResponseEvent($this->createStub(HttpKernelInterface::class), Request::create('/'), $type, $response));

        return $response;
    }
}
