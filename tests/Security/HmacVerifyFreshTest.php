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

use Middag\Framework\Security\Enum\SignatureEncoding;
use Middag\Framework\Security\HmacSignatureVerifier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Clock\MockClock;

/**
 * FW-023: verifyFresh() binds the timestamp to the signed payload.
 *
 * @internal
 */
#[CoversClass(HmacSignatureVerifier::class)]
final class HmacVerifyFreshTest extends TestCase
{
    private const string SECRET = 'whsec_test';

    private const int NOW = 1_700_000_000;

    private const string BODY = '{"id":"evt_1"}';

    #[Test]
    public function aFreshGenuineRequestVerifies(): void
    {
        self::assertTrue($this->verifier()->verifyFresh(self::SECRET, self::BODY, $this->sign(self::NOW), self::NOW, 300, $this->stripe()));
    }

    #[Test]
    public function aStaleTimestampFailsEvenWithAValidSignature(): void
    {
        $t = self::NOW - 301;

        self::assertFalse($this->verifier()->verifyFresh(self::SECRET, self::BODY, $this->sign($t), $t, 300, $this->stripe()));
        self::assertTrue($this->verifier()->verifyFresh(self::SECRET, self::BODY, $this->sign(self::NOW - 300), self::NOW - 300, 300, $this->stripe()), 'the boundary is inclusive');
    }

    #[Test]
    public function aFutureTimestampFailsEvenWithAValidSignature(): void
    {
        $t = self::NOW + 301;

        self::assertFalse($this->verifier()->verifyFresh(self::SECRET, self::BODY, $this->sign($t), $t, 300, $this->stripe()));
        self::assertTrue($this->verifier()->verifyFresh(self::SECRET, self::BODY, $this->sign(self::NOW + 300), self::NOW + 300, 300, $this->stripe()));
    }

    #[Test]
    public function replayingAnOldSignatureUnderAFreshHeaderTimestampFails(): void
    {
        // The attacker captured an old request and only rewrites the header.
        $old = self::NOW - 10_000;
        $signatureOfOld = $this->sign($old);

        self::assertFalse($this->verifier()->verifyFresh(self::SECRET, self::BODY, $signatureOfOld, self::NOW, 300, $this->stripe()));
        // Control: the old request does not verify as fresh with its own timestamp either.
        self::assertFalse($this->verifier()->verifyFresh(self::SECRET, self::BODY, $signatureOfOld, $old, 300, $this->stripe()));
    }

    #[Test]
    public function aBuilderThatIgnoresTheTimestampIsRefused(): void
    {
        $ignores = static fn (int $t, string $b): string => $b;
        $signature = $this->verifier()->computeSignature(self::SECRET, self::BODY);

        // The unsigned-timestamp trap: a valid signature over the body alone
        // must not let any header timestamp through.
        self::assertTrue($this->verifier()->verify(self::SECRET, self::BODY, $signature));
        self::assertFalse($this->verifier()->verifyFresh(self::SECRET, self::BODY, $signature, self::NOW, 300, $ignores));
    }

    #[Test]
    public function aBuilderThatIgnoresTheTimestampIsRefusedEvenWhenTheBodyContainsItsDigits(): void
    {
        $body = 'ts=' . self::NOW;
        $ignores = static fn (int $t, string $b): string => $b;
        $signature = $this->verifier()->computeSignature(self::SECRET, $body);

        self::assertFalse($this->verifier()->verifyFresh(self::SECRET, $body, $signature, self::NOW, 300, $ignores));
    }

    #[Test]
    public function aBuilderThatUsesTheTimestampIsAcceptedEvenWhenTheBodyContainsItsDigits(): void
    {
        $body = 'ts=' . self::NOW;

        self::assertTrue($this->verifier()->verifyFresh(self::SECRET, $body, $this->sign(self::NOW, $body), self::NOW, 300, $this->stripe()));
    }

    #[Test]
    public function aBuilderThatReturnsANonStringIsRefusedWithoutThrowing(): void
    {
        $bad = static fn (int $t, string $b): mixed => null;

        // @phpstan-ignore argument.type
        self::assertFalse($this->verifier()->verifyFresh(self::SECRET, self::BODY, 'x', self::NOW, 300, $bad));
    }

    #[Test]
    public function aTamperedBodyOrWrongSecretOrJunkSignatureFails(): void
    {
        $v = $this->verifier();
        $sig = $this->sign(self::NOW);

        self::assertFalse($v->verifyFresh(self::SECRET, self::BODY . ' ', $sig, self::NOW, 300, $this->stripe()));
        self::assertFalse($v->verifyFresh('other', self::BODY, $sig, self::NOW, 300, $this->stripe()));
        self::assertFalse($v->verifyFresh(self::SECRET, self::BODY, '', self::NOW, 300, $this->stripe()));
        self::assertFalse($v->verifyFresh(self::SECRET, self::BODY, substr($sig, 0, 10), self::NOW, 300, $this->stripe()));
        self::assertFalse($v->verifyFresh(self::SECRET, self::BODY, strtoupper($sig) . '!', self::NOW, 300, $this->stripe()));
    }

    #[Test]
    public function theBuilderReceivesTheTimestampAndTheRawBody(): void
    {
        $seen = null;
        $spy = static function (int $t, string $b) use (&$seen): string {
            $seen ??= [$t, $b];

            return "{$t}.{$b}";
        };

        $this->verifier()->verifyFresh(self::SECRET, self::BODY, 'x', self::NOW, 300, $spy);

        self::assertSame([self::NOW, self::BODY], $seen);
    }

    #[Test]
    public function aZeroToleranceAcceptsOnlyTheCurrentSecond(): void
    {
        self::assertTrue($this->verifier()->verifyFresh(self::SECRET, self::BODY, $this->sign(self::NOW), self::NOW, 0, $this->stripe()));
        self::assertFalse($this->verifier()->verifyFresh(self::SECRET, self::BODY, $this->sign(self::NOW - 1), self::NOW - 1, 0, $this->stripe()));
    }

    #[Test]
    public function verifyStaysUnchangedAndKnowsNothingOfTime(): void
    {
        $old = self::NOW - 1_000_000;
        $payload = "{$old}." . self::BODY;

        self::assertTrue($this->verifier()->verify(self::SECRET, $payload, $this->verifier()->computeSignature(self::SECRET, $payload)));
    }

    #[Test]
    public function theBase64EncodingWorksThroughVerifyFresh(): void
    {
        $v = new HmacSignatureVerifier('sha256', SignatureEncoding::Base64, new MockClock('@' . self::NOW));
        $sig = $v->computeSignature(self::SECRET, self::NOW . '.' . self::BODY);

        self::assertTrue($v->verifyFresh(self::SECRET, self::BODY, $sig, self::NOW, 300, $this->stripe()));
    }

    #[Test]
    public function theSignatureCompareIsConstantTime(): void
    {
        // Timing cannot be asserted reliably in a unit test; pin the primitive
        // instead: hash_equals() for the compare, no loose or `===` compare of
        // two signatures (a loose `==` also treats "0e12" and "0e34" as equal).
        $source = (string) file_get_contents((string) (new ReflectionClass(HmacSignatureVerifier::class))->getFileName());

        self::assertStringContainsString('hash_equals($this->computeSignature($secret, $payload), $expectedSignature)', $source);
        self::assertDoesNotMatchRegularExpression('/computeSignature\([^)]*\)\s*[!=]==?\s*\$expectedSignature/', $source);
    }

    #[Test]
    public function anEmptySecretIsRefusedEvenWithASignatureComputedWithTheEmptyKey(): void
    {
        $v = $this->verifier();
        $payload = self::NOW . '.' . self::BODY;
        $forged = $v->computeSignature('', $payload);

        self::assertFalse($v->verify('', $payload, $forged));
        self::assertFalse($v->verifyFresh('', self::BODY, $forged, self::NOW, 300, $this->stripe()));
    }

    #[Test]
    public function aNonEmptySecretStillVerifiesAfterTheEmptySecretGuard(): void
    {
        $payload = self::NOW . '.' . self::BODY;

        self::assertTrue($this->verifier()->verify(self::SECRET, $payload, $this->verifier()->computeSignature(self::SECRET, $payload)));
    }

    private function verifier(): HmacSignatureVerifier
    {
        return new HmacSignatureVerifier('sha256', SignatureEncoding::Hex, new MockClock('@' . self::NOW));
    }

    private function stripe(): callable
    {
        return static fn (int $t, string $b): string => "{$t}.{$b}";
    }

    private function sign(int $timestamp, string $body = self::BODY): string
    {
        return $this->verifier()->computeSignature(self::SECRET, "{$timestamp}.{$body}");
    }
}
