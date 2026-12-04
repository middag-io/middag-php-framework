<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Security;

use Middag\Framework\Security\HmacSignatureVerifier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * FW-023: the documented Stripe and Slack builders against fixed vectors,
 * through verifyFresh().
 *
 * @internal
 */
#[CoversClass(HmacSignatureVerifier::class)]
final class HmacProviderVectorsTest extends TestCase
{
    /**
     * Slack's published request-verification example (api.slack.com/authentication/verifying-requests-from-slack).
     */
    #[Test]
    public function slackPublishedVectorVerifies(): void
    {
        $secret = '8f742231b10e8888abcd99yyyzzz85a5';
        $timestamp = 1_531_420_618;
        $body = 'token=xyzz0WbapA4vBCDEFasx0q6G&team_id=T1DC2JH3J&team_domain=testteamnow&channel_id=G8PSS9T3V&channel_name=foobar&user_id=U2CERLKJA&user_name=roadrunner&command=%2Fwebhook-collect&text=&response_url=https%3A%2F%2Fhooks.slack.com%2Fcommands%2FT1DC2JH3J%2F397700885554%2F96rGlfmibIGlgcZRskXaIFfN&trigger_id=398738663015.47445629121.803a0bc887a14d10d2c447fce8b6703c';
        $signature = 'a2114d57b48eac39b9ad189dd8316235a7b4a8d21a10bd27519666489c69b503'; // header value without "v0="
        $builder = static fn (int $t, string $b): string => "v0:{$t}:{$b}";

        $verifier = new HmacSignatureVerifier(clock: new MockClock('@' . ($timestamp + 60)));

        self::assertTrue($verifier->verifyFresh($secret, $body, $signature, $timestamp, 300, $builder));
        self::assertFalse($verifier->verifyFresh($secret, $body . '&x=1', $signature, $timestamp, 300, $builder));
        self::assertFalse((new HmacSignatureVerifier(clock: new MockClock('@' . ($timestamp + 3600))))->verifyFresh($secret, $body, $signature, $timestamp, 300, $builder));
    }

    /**
     * Stripe scheme ("{t}.{payload}", HMAC-SHA256, hex). The expected value was
     * computed independently with the openssl CLI:
     * printf '1492774577.<body>' | openssl dgst -sha256 -hmac whsec_test_secret.
     */
    #[Test]
    public function stripeSchemeVectorVerifies(): void
    {
        $secret = 'whsec_test_secret';
        $timestamp = 1_492_774_577;
        $body = "{\n  \"id\": \"evt_test_webhook\",\n  \"object\": \"event\"\n}";
        $signature = 'c2f890decbc5ede7c5060bb9a6d31e0626a4342bacb9aeae2adb1bcea72f9812';
        $builder = static fn (int $t, string $b): string => "{$t}.{$b}";

        $verifier = new HmacSignatureVerifier(clock: new MockClock('@' . ($timestamp + 10)));

        self::assertTrue($verifier->verifyFresh($secret, $body, $signature, $timestamp, 300, $builder));
        self::assertFalse($verifier->verifyFresh($secret, $body, $signature, $timestamp + 1, 300, $builder), 'a header timestamp one second off breaks the signature');
    }
}
