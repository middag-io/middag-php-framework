<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Auth;

use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Contract\SessionGenerationStoreInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Csrf\TokenStorage\ClearableTokenStorageInterface;

/**
 * A login never hands over what the session of another person held.
 *
 * It runs on `main` too, where the two cases of an ended session are skipped.
 *
 * @internal
 */
#[CoversClass(SessionAuthenticator::class)]
final class SessionOfAnotherPersonTest extends TestCase
{
    private Session $session;

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->session = new Session(new MockArraySessionStorage());
        $this->clock = new MockClock('2027-01-01 08:00:00');
    }

    #[Test]
    public function aSessionThatIsOverLeavesNothing(): void
    {
        $this->needs('lifetime');
        $this->open()->login(1);
        $this->session->set('draft', 'of person 1');
        $this->clock->sleep(13 * 3600);

        $this->open()->login(2);

        self::assertNull($this->session->get('draft'));
    }

    #[Test]
    public function aSessionThatWasEndedElsewhereLeavesNothing(): void
    {
        $this->needs('generations');
        $store = new class implements SessionGenerationStoreInterface {
            public int $now = 0;

            public function current(int|string $userId): int
            {
                return $userId === 1 ? $this->now : 0;
            }

            public function advance(int|string $userId): int
            {
                return ++$this->now;
            }
        };
        $this->open($store)->login(1);
        $this->session->set('draft', 'of person 1');
        $store->advance(1);

        $this->open($store)->login(2);

        self::assertNull($this->session->get('draft'));
    }

    #[Test]
    public function aSessionStillOpenOfAnotherPersonLeavesNothing(): void
    {
        $this->open()->login(1);
        $this->session->set('draft', 'of person 1');

        $this->open()->login(2);

        self::assertNull($this->session->get('draft'));
    }

    /** Control: what a visitor did before the login stays. */
    #[Test]
    public function whatAVisitorDidStays(): void
    {
        $this->session->set('cart', 3);

        $this->open()->login(2);

        self::assertSame(3, $this->session->get('cart'));
    }

    /** Control: the same person, still logged in, loses nothing. */
    #[Test]
    public function theSamePersonLosesNothing(): void
    {
        $this->open()->login(1);
        $this->session->set('draft', 'of person 1');

        $this->open()->login(1);

        self::assertSame('of person 1', $this->session->get('draft'));
    }

    /** A new request over the same session. */
    private function open(?SessionGenerationStoreInterface $store = null): SessionAuthenticator
    {
        $request = Request::create('/login', 'POST');
        $request->setSession($this->session);
        $stack = new RequestStack();
        $stack->push($request);
        $arguments = [$this->session, $this->createStub(ClearableTokenStorageInterface::class), '/login', $stack];

        if (self::has('lifetime')) {
            array_push($arguments, $store, $this->clock);
        }

        return new SessionAuthenticator(...$arguments);
    }

    private function needs(string $parameter): void
    {
        if (!self::has($parameter)) {
            self::markTestSkipped('This version does not end a session by itself.');
        }
    }

    private static function has(string $parameter): bool
    {
        foreach ((new ReflectionMethod(SessionAuthenticator::class, '__construct'))->getParameters() as $known) {
            if ($known->getName() === $parameter) {
                return true;
            }
        }

        return false;
    }
}
