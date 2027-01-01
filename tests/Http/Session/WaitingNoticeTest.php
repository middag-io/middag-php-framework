<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Session;

use Closure;
use Middag\Framework\Http\Inertia\InertiaConfiguration;
use Middag\Framework\Http\Inertia\InertiaManager;
use Middag\Framework\Http\Inertia\InertiaResponse;
use Middag\Framework\Http\Session\FlashedErrors;
use Middag\Framework\Http\Session\FlashShareListener;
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
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;

/**
 * A notice waits for the page that shows it: an answer that does not write it leaves it
 * for the next one, however many come before.
 *
 * @internal
 */
#[CoversClass(FlashShareListener::class)]
#[CoversClass(InertiaResponse::class)]
final class WaitingNoticeTest extends TestCase
{
    protected function setUp(): void
    {
        InertiaManager::flush();
    }

    protected function tearDown(): void
    {
        InertiaManager::flush();
    }

    /**
     * @param array<string, string> $headers
     */
    #[Test]
    #[DataProvider('answersWithNoNotice')]
    public function anAnswerThatDoesNotShowTheNoticeLeavesItForTheNextPage(int $status, Closure $action, array $headers = []): void
    {
        $session = self::sessionWithANotice();

        $response = self::ask($session, $action, $headers);

        self::assertSame($status, $response->getStatusCode(), (string) $response->getContent());
        self::assertStringNotContainsString('Paid.', (string) $response->getContent());
        self::assertSame(['Paid.'], self::noticesOf(self::ask($session, self::page(...))));
        self::assertSame([], self::noticesOf(self::ask($session, self::page(...))), 'and the page spends it');
    }

    /**
     * @return iterable<string, array{0: int, 1: Closure, 2?: array<string, string>}>
     */
    public static function answersWithNoNotice(): iterable
    {
        $partial = ['X-Inertia-Partial-Component' => 'Orders'];

        yield 'a partial visit that asks for something else' => [200, self::page(...), $partial + ['X-Inertia-Partial-Data' => 'orders']];

        yield 'a partial visit that asks for everything but it' => [200, self::page(...), $partial + ['X-Inertia-Partial-Except' => 'flash']];

        yield 'a new version' => [409, self::page(...), ['X-Inertia-Version' => 'of-yesterday']];

        yield 'a page that the client asks for ahead' => [200, self::page(...), ['Purpose' => 'prefetch']];

        yield 'a page that the browser asks for ahead' => [200, self::page(...), ['Sec-Purpose' => 'prefetch;prerender']];

        yield 'a page that fails while it is made' => [500, static fn (): InertiaResponse => new InertiaResponse('Orders', ['orders' => static fn (): never => throw new RuntimeException('No orders.')])];

        yield 'an exception' => [500, static fn (): never => throw new RuntimeException('No orders.')];

        yield 'a redirect' => [302, static fn (): Response => new RedirectResponse('/orders')];

        yield 'nothing' => [204, static fn (): Response => new Response('', 204)];

        yield 'not found' => [404, static fn (): Response => new Response('', 404)];

        yield 'a conflict with no address' => [409, static fn (): Response => new Response('', 409)];

        yield 'what was made' => [201, static fn (): Response => new JsonResponse(['id' => 7], 201)];
    }

    /**
     * @param array<string, string> $headers
     */
    #[Test]
    #[DataProvider('answersWithTheNotice')]
    public function anAnswerThatShowsTheNoticeSpendsIt(array $headers): void
    {
        $session = self::sessionWithANotice();

        self::assertSame(['Paid.'], self::noticesOf(self::ask($session, self::page(...), $headers)));
        self::assertSame([], $session->getFlashBag()->peekAll());
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function answersWithTheNotice(): iterable
    {
        yield 'a whole page' => [[]];

        yield 'a partial visit that asks for it' => [['X-Inertia-Partial-Component' => 'Orders', 'X-Inertia-Partial-Data' => 'orders,flash']];

        yield 'a partial visit for another page, which gets a whole one' => [['X-Inertia-Partial-Component' => 'Bills', 'X-Inertia-Partial-Data' => 'orders']];
    }

    #[Test]
    public function onlyTheHeadersOfAPageLeaveTheNotice(): void
    {
        $session = self::sessionWithANotice();

        self::assertSame(200, self::ask($session, self::page(...), method: 'HEAD')->getStatusCode());
        self::assertSame(['Paid.'], self::noticesOf(self::ask($session, self::page(...))));
    }

    /** The client may show the page that it asked for ahead: the prop has its form, with nothing in it. */
    #[Test]
    public function aPageAskedForAheadHasTheEmptyProp(): void
    {
        $content = (string) self::ask(self::sessionWithANotice(), self::page(...), ['Purpose' => 'prefetch'])->getContent();

        self::assertStringContainsString('"flash":{}', $content);
    }

    /** A page may have a prop of its own with this name, which is not of the session. */
    #[Test]
    public function thePropOfThePageItselfIsAlwaysThere(): void
    {
        $page = static fn (): InertiaResponse => new InertiaResponse('Orders', ['flash' => ['success' => ['Mine.']]]);

        self::assertSame(['Mine.'], self::noticesOf(self::ask(self::sessionWithANotice(), $page, ['Purpose' => 'prefetch'])));
    }

    /** The form was refused right after a deploy: the browser loads the page again, and that one says why. */
    #[Test]
    public function theErrorsPassThroughANewVersion(): void
    {
        $session = StandaloneSession::session();
        (new FlashedErrors($session))->flash(new FormErrors(['title' => 'Required.']));

        self::assertSame(409, self::ask($session, self::page(...), ['X-Inertia-Version' => 'of-yesterday'])->getStatusCode());

        $errors = static fn (): mixed => json_decode((string) self::ask($session, self::page(...))->getContent(), true)['props']['errors'] ?? null;
        self::assertSame(['title' => 'Required.'], $errors());
        self::assertSame([], $errors(), 'and once');
    }

    /** The client keeps that page, and may show it after another form. */
    #[Test]
    #[TestWith([['Purpose' => 'prefetch']])]
    #[TestWith([['Purpose' => 'Prefetch']])]
    #[TestWith([['Sec-Purpose' => 'prefetch;prerender']])]
    #[TestWith([[], 'HEAD'])]
    public function theErrorsWaitForAPageThatIsSeen(array $headers, string $method = 'GET'): void
    {
        $session = self::sessionWithANotice();
        (new FlashedErrors($session))->flash(new FormErrors(['title' => 'Required.']));
        $propsOf = static fn (Response $response): array => json_decode((string) $response->getContent(), true)['props'] ?? [];

        $ahead = $propsOf(self::ask($session, self::page(...), $headers, $method));
        self::assertSame([[], []], [$ahead['errors'] ?? [], $ahead['flash']['success'] ?? []]);

        $seen = $propsOf(self::ask($session, self::page(...)));
        self::assertSame([['title' => 'Required.'], ['Paid.']], [$seen['errors'], $seen['flash']['success']]);
    }

    /** They are of the form that was just sent: any other answer spends them. */
    #[Test]
    public function theErrorsDoNotWaitForAnotherAnswer(): void
    {
        $session = StandaloneSession::session();
        (new FlashedErrors($session))->flash(new FormErrors(['title' => 'Required.']));

        self::ask($session, static fn (): Response => new Response('', 204));

        self::assertFalse($session->has(FlashedErrors::DEFAULT_KEY));
    }

    /** Only a visit of the client that reads: a document has the page, and what was sent runs. */
    #[Test]
    public function onlyAVisitThatReadsIsSentToTheNewVersion(): void
    {
        $old = ['X-Inertia-Version' => 'of-yesterday'];

        self::assertSame(200, self::ask(self::sessionWithANotice(), self::page(...), $old, 'POST')->getStatusCode());
        self::assertSame(200, self::ask(self::sessionWithANotice(), self::page(...), $old, inertia: false)->getStatusCode());
    }

    /** What the action says shows in the page that it answers. */
    #[Test]
    public function aNoticeOfThisRequestShowsWithTheOneThatWaited(): void
    {
        $session = self::sessionWithANotice();
        $action = static function () use ($session): InertiaResponse {
            $session->getFlashBag()->add('success', 'Sent.');

            return self::page();
        };

        self::assertSame(['Paid.', 'Sent.'], self::noticesOf(self::ask($session, $action)));
    }

    private static function page(): InertiaResponse
    {
        return new InertiaResponse('Orders', ['orders' => [1, 2]]);
    }

    private static function sessionWithANotice(): Session
    {
        $session = StandaloneSession::session();
        $session->getFlashBag()->add('success', 'Paid.');

        return $session;
    }

    /**
     * @return list<string>
     */
    private static function noticesOf(Response $response): array
    {
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['props']['flash']['success'] ?? [];
    }

    /**
     * @param array<string, string> $headers
     */
    private static function ask(Session $session, Closure $action, array $headers = [], string $method = 'GET', bool $inertia = true): Response
    {
        InertiaManager::flush();
        $harness = KernelHarness::create()->route('orders', '/orders', $action)
            ->service('test.session', new AttachSessionListener($session))
            ->service(InertiaConfiguration::class, new InertiaConfiguration(version: 'of-today'));
        $harness->configure(static function (ContainerBuilder $container): void {
            AttachSessionListener::tag($container, 'test.session');
            $container->register(FlashShareListener::class, FlashShareListener::class)
                ->addTag('kernel.event_listener', ['event' => 'kernel.request', 'method' => '__invoke', 'priority' => 120]);
        });

        $request = Request::create('http://localhost/orders', $method, cookies: [$session->getName() => 'previous']);
        $request->headers->add($headers + ($inertia ? ['X-Inertia' => 'true'] : []));

        return $harness->handleRequest($request);
    }
}
