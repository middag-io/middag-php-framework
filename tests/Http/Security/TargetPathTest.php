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

use Middag\Framework\Http\Security\TargetPath;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The target path: saved for a safe, non-XHR request, pulled once, and only a
 * local path is ever returned.
 *
 * @internal
 */
#[CoversClass(TargetPath::class)]
final class TargetPathTest extends TestCase
{
    #[Test]
    public function savesForSafeRequestsAndPullsOnce(): void
    {
        $session = new Session(new MockArraySessionStorage());

        TargetPath::save($session, Request::create('/orders?page=2'));

        self::assertSame('/orders?page=2', TargetPath::peek($session));
        self::assertSame('/orders?page=2', $session->get(TargetPath::KEY), 'the key is public and documented');
        self::assertSame('/orders?page=2', TargetPath::pull($session));
        self::assertNull(TargetPath::peek($session), 'a pull removes the value');
        self::assertSame('/home', TargetPath::pull($session, '/home'));
    }

    #[Test]
    public function anUnsafeOrXhrRequestIsNotSaved(): void
    {
        $session = new Session(new MockArraySessionStorage());

        TargetPath::save($session, Request::create('/orders', 'POST'));
        TargetPath::save($session, Request::create('/orders', 'GET', server: ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']));

        self::assertNull(TargetPath::peek($session));
    }

    #[Test]
    public function anInertiaVisitIsSaved(): void
    {
        $session = new Session(new MockArraySessionStorage());

        TargetPath::save($session, Request::create('/orders', 'GET', server: ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_X_INERTIA' => 'true']));

        self::assertSame('/orders', TargetPath::peek($session));
    }

    #[Test]
    #[DataProvider('notLocal')]
    public function aNonLocalPathGivesTheDefault(string $value): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set(TargetPath::KEY, $value);

        self::assertNull(TargetPath::peek($session));
        self::assertSame('/fallback', TargetPath::pull($session, '/fallback'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notLocal(): iterable
    {
        yield 'foreign url' => ['https://evil.example/x'];

        yield 'protocol-relative' => ['//evil.example/x'];

        yield 'backslash host' => ['/\evil.example'];

        yield 'double backslash' => ['\\\evil.example'];

        yield 'no leading slash' => ['orders'];

        yield 'javascript' => ['javascript:alert(1)'];

        yield 'carriage return' => ["/ok\r\nLocation: https://evil.example"];

        yield 'encoded line break' => ['/ok%0d%0aLocation:%20https://evil.example'];

        yield 'tab' => ["/ok\tmore"];

        yield 'empty' => [''];
    }

    #[Test]
    public function aNonStringValueGivesTheDefault(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set(TargetPath::KEY, ['/orders']);

        self::assertSame('/', TargetPath::pull($session));
    }

    #[Test]
    public function targetOfGivesTheLocalPathOnlyWhenSaveWouldSave(): void
    {
        $xhr = Request::create('/orders');
        $xhr->headers->set('X-Requested-With', 'XMLHttpRequest');

        $inertia = Request::create('/orders');
        $inertia->headers->set('X-Requested-With', 'XMLHttpRequest');
        $inertia->headers->set('X-Inertia', 'true');

        self::assertSame('/orders?page=2', TargetPath::targetOf(Request::create('http://attacker.example/orders?page=2')));
        self::assertNull(TargetPath::targetOf(Request::create('/orders', 'POST')));
        self::assertNull(TargetPath::targetOf($xhr));
        self::assertSame('/orders', TargetPath::targetOf($inertia));
    }
}
