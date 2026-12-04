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

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PasswordHasher\Hasher\NativePasswordHasher;

/**
 * FW-023: bcrypt pre-hash behaviour of Symfony's NativePasswordHasher, proven on
 * whichever vendor line is installed (7.4 or 8.1), so a vendor change shows in CI.
 *
 * The cases mirror Symfony's own NativePasswordHasherTest
 * (testBcryptWithLongPassword, testBcryptWithNulByte, testCost, testNeedsRehash,
 * testValidation, testCheckPasswordLength).
 *
 * @internal
 */
#[CoversNothing]
final class PasswordHasherParityTest extends TestCase
{
    #[Test]
    public function twoPasswordsOver72BytesDifferingOnlyAtByte73DoNotVerifyTheSame(): void
    {
        $a = str_repeat('a', 72) . 'X';
        $b = str_repeat('a', 72) . 'Y';
        self::assertSame(73, strlen($a));

        $hasher = $this->hasher();
        $hash = $hasher->hash($a);

        self::assertTrue($hasher->verify($hash, $a));
        self::assertFalse($hasher->verify($hash, $b), 'bcrypt alone would read only the first 72 bytes');
        self::assertFalse($hasher->verify($hash, str_repeat('a', 72)), 'the 72-byte prefix must not verify either');
    }

    #[Test]
    public function aPasswordWithANulByteVerifiesOnlyAgainstItself(): void
    {
        $a = "abc\0def";
        $b = "abc\0xyz";
        $hasher = $this->hasher();
        $hash = $hasher->hash($a);

        self::assertTrue($hasher->verify($hash, $a));
        self::assertFalse($hasher->verify($hash, $b), 'bcrypt alone stops at the NUL byte');
        self::assertFalse($hasher->verify($hash, 'abc'));
    }

    #[Test]
    public function aShortPasswordStaysVerifiableAgainstAPlainBcryptHash(): void
    {
        $hash = password_hash('secret', \PASSWORD_BCRYPT, ['cost' => 4]);

        self::assertTrue($this->hasher()->verify($hash, 'secret'));
        self::assertFalse($this->hasher()->verify($hash, 'secreT'));
    }

    #[Test]
    public function anEmptyPasswordNeverVerifies(): void
    {
        $hasher = $this->hasher();

        self::assertFalse($hasher->verify($hasher->hash('x'), ''));
        // Even against a hash of the empty string.
        self::assertFalse($hasher->verify(password_hash('', \PASSWORD_BCRYPT, ['cost' => 4]), ''));
    }

    #[Test]
    #[DataProvider('garbageHashes')]
    public function aGarbageHashNeverVerifies(string $garbage): void
    {
        self::assertFalse($this->hasher()->verify($garbage, 'secret'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function garbageHashes(): iterable
    {
        yield 'empty' => [''];

        yield 'not a hash' => ['not-a-hash'];

        yield 'truncated bcrypt' => ['$2y$04$abc'];
    }

    #[Test]
    public function costOutOfRangeIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new NativePasswordHasher(cost: 3);
    }

    #[Test]
    public function needsRehashFollowsTheConfiguredCost(): void
    {
        $weak = new NativePasswordHasher(cost: 4);
        $strong = new NativePasswordHasher(cost: 5);
        $hash = $weak->hash('secret');

        self::assertFalse($weak->needsRehash($hash));
        self::assertTrue($strong->needsRehash($hash));
    }

    private function hasher(): NativePasswordHasher
    {
        // Low cost keeps the suite fast; the pre-hash does not depend on it.
        return new NativePasswordHasher(cost: 4);
    }
}
