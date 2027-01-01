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

use Middag\Framework\Bus\Context\Impersonation;
use Middag\Framework\Bus\Context\UserContextStamp;
use Middag\Framework\Bus\Middleware\UserContextFrame;
use Middag\Framework\Runtime\Internal\StandaloneUserContextResolver;
use Middag\Framework\Tests\Http\Support\StubAuthenticator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * While the bus handles a message, the standalone resolver answers with the
 * user of that message's stamp, not the request's (FW-008).
 *
 * @internal
 */
#[CoversClass(StandaloneUserContextResolver::class)]
final class StandaloneUserContextResolverTest extends TestCase
{
    private RequestStack $requests;

    private UserContextFrame $frame;

    protected function setUp(): void
    {
        $this->requests = new RequestStack();
        $this->requests->push(Request::create('/'));

        $this->frame = new UserContextFrame();
    }

    #[Test]
    public function withNoMessageBeingHandledTheRequestUserActs(): void
    {
        self::assertSame(1, $this->resolver()->getCurrentUserId());
    }

    #[Test]
    public function aMessageStampedForSystemWorkHasNoUserInsideARequest(): void
    {
        $this->frame->open(null);

        self::assertNull($this->resolver()->getCurrentUserId());
    }

    #[Test]
    public function aMessageStampedForAnotherUserCarriesThatUserInsideARequest(): void
    {
        $this->frame->open(new UserContextStamp('sender'));

        self::assertSame('sender', $this->resolver()->getCurrentUserId());
    }

    #[Test]
    public function theRequestUserActsAgainOnceTheMessageIsHandled(): void
    {
        $this->frame->open(null);
        $this->frame->close();

        self::assertSame(1, $this->resolver()->getCurrentUserId());
    }

    #[Test]
    public function aFrameOpenWithNoRequestStillAnswersWithItsUser(): void
    {
        $this->requests->pop();
        $this->frame->open(new UserContextStamp(7));

        self::assertSame(7, $this->resolver()->getCurrentUserId());
    }

    #[Test]
    public function aMessageSentWhileOnePersonActedAsAnotherKeepsTheTwoNames(): void
    {
        self::assertNull($this->resolver()->getImpersonation());

        $this->frame->open(new UserContextStamp(42, new Impersonation(7, ['course' => 3])));

        self::assertSame(42, $this->resolver()->getCurrentUserId());
        self::assertSame(7, $this->resolver()->getImpersonation()?->actorId);

        $this->frame->close();
        self::assertNull($this->resolver()->getImpersonation());
    }

    #[Test]
    public function withoutAFrameTheRequestUserActs(): void
    {
        $resolver = new StandaloneUserContextResolver($this->requests, static fn (): StubAuthenticator => new StubAuthenticator(authenticated: true));

        self::assertSame(1, $resolver->getCurrentUserId());
    }

    private function resolver(): StandaloneUserContextResolver
    {
        return new StandaloneUserContextResolver(
            $this->requests,
            static fn (): StubAuthenticator => new StubAuthenticator(authenticated: true),
            $this->frame,
        );
    }
}
