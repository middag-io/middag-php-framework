<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Security;

use Middag\Framework\Form\Validation\ServerConstraints;
use Middag\Framework\Security\UnicodePasswordHasher;
use Middag\Ui\Shared\Enum\FieldType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SensitiveParameter;
use Symfony\Component\PasswordHasher\Exception\InvalidPasswordException;
use Symfony\Component\PasswordHasher\Hasher\NativePasswordHasher;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 */
#[CoversClass(UnicodePasswordHasher::class)]
#[CoversClass(ServerConstraints::class)]
final class UnicodePasswordHasherTest extends TestCase
{
    /** "ã" as one character, and as an "a" and a tilde. */
    private const string ONE = "senh\u{E3}o";

    private const string TWO = "senha\u{303}o";

    #[Test]
    public function theSamePasswordInTheTwoFormsOpensInTheTwoOrders(): void
    {
        $hasher = $this->hasher();

        foreach ([[self::ONE, self::TWO], [self::TWO, self::ONE], [self::TWO, self::TWO]] as [$kept, $typed]) {
            self::assertTrue($hasher->verify($hasher->hash($kept), $typed));
        }

        self::assertFalse($hasher->verify($hasher->hash(self::ONE), 'senhao'));
    }

    #[Test]
    public function whatOnlyLooksAlikeIsAnotherPassword(): void
    {
        $hasher = $this->hasher();

        self::assertFalse($hasher->verify($hasher->hash("\u{FB01}m"), 'fim'));
        self::assertFalse($hasher->verify($hasher->hash("\u{FF21}bc"), 'Abc'));
    }

    #[Test]
    #[DataProvider('unusual')]
    public function anUnusualPasswordOpensOnlyWithItself(string $password, string $other): void
    {
        $hasher = $this->hasher();
        $hash = $hasher->hash($password);

        self::assertTrue($hasher->verify($hash, $password));
        self::assertFalse($hasher->verify($hash, $other));
        self::assertFalse($hasher->verify($hash, ''));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unusual(): iterable
    {
        yield 'bytes that are not UTF-8' => ["caf\xE9", "caf\xE8"];

        yield 'a NUL byte' => ["abc\0def", "abc\0xyz"];

        yield '72 bytes' => [str_repeat('a', 72), str_repeat('a', 71)];

        yield '73 bytes' => [str_repeat('a', 72) . 'X', str_repeat('a', 72) . 'Y'];
    }

    #[Test]
    #[DataProvider('sizes')]
    public function theFormAndTheHasherAcceptTheSameSizes(string $password, bool $fits): void
    {
        $hasher = $this->hasher();
        $violations = Validation::createValidator()->validate($password, ServerConstraints::typeConstraints(FieldType::Password));
        self::assertCount($fits ? 0 : 1, $violations);

        if ($fits) {
            self::assertTrue($hasher->verify($hasher->hash($password), $password));

            return;
        }

        self::assertFalse($hasher->verify($hasher->hash('x'), $password));
        self::assertNull($hasher->rehash($hasher->hash('x'), $password));
        $this->expectException(InvalidPasswordException::class);
        $hasher->hash($password);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function sizes(): iterable
    {
        yield '4096 bytes' => [str_repeat('a', 4096), true];

        yield '4097 bytes' => [str_repeat('a', 4097), false];

        yield '4096 after NFC, and 6144 as typed' => [str_repeat("a\u{303}", 2048), true];

        yield '4098 after NFC' => [str_repeat("a\u{303}", 2049), false];

        // U+1D160 becomes three characters: 4 bytes are 12.
        yield '4092 after NFC, and 1364 as typed' => [str_repeat("\u{1D160}", 341), true];

        yield '4104 after NFC, and 1368 as typed' => [str_repeat("\u{1D160}", 342), false];

        // One syllable of Hangul, in three characters of 3 bytes, becomes one of 3.
        yield '4095 after NFC, and 12285 as typed' => [str_repeat("\u{1100}\u{1161}\u{11A8}", 1365), true];

        yield '4098 after NFC, and 12294 as typed' => [str_repeat("\u{1100}\u{1161}\u{11A8}", 1366), false];

        yield 'over the limit before NFC' => [str_repeat('a', 12289), false];
    }

    #[Test]
    public function aHashMadeWithoutNfcOpensAndIsMadeAgain(): void
    {
        $hasher = $this->hasher();
        $old = $this->native()->hash(self::TWO);

        self::assertTrue($hasher->verify($old, self::TWO));
        self::assertFalse($hasher->verify($old, self::ONE), 'only the form that made it opens it');

        $new = $hasher->rehash($old, self::TWO);
        self::assertNotNull($new);
        self::assertTrue($hasher->verify($new, self::ONE));
        self::assertTrue($hasher->verify($new, self::TWO));
        self::assertTrue($this->native()->verify($new, self::ONE));
    }

    #[Test]
    public function theCostThatChangedMakesItAgain(): void
    {
        $hasher = new UnicodePasswordHasher($this->native(5));
        $old = $this->hasher()->hash(self::ONE);
        self::assertTrue($hasher->needsRehash($old));

        foreach ([self::ONE, self::TWO] as $typed) {
            $new = $hasher->rehash($old, $typed);
            self::assertNotNull($new);
            self::assertFalse($hasher->needsRehash($new));
            self::assertTrue($hasher->verify($new, self::ONE));
        }
    }

    /** Who forgets `verify()` must not change the password of a person. */
    #[Test]
    public function aWrongPasswordNeverGivesAHash(): void
    {
        foreach ([$this->hasher(), new UnicodePasswordHasher($this->native(5))] as $hasher) {
            foreach ([self::ONE, self::TWO] as $kept) {
                $hash = $this->native()->hash($kept);

                foreach (["err\u{E3}o", "erra\u{303}o", 'error', ''] as $wrong) {
                    self::assertNull($hasher->rehash($hash, $wrong));
                }
            }
        }
    }

    #[Test]
    public function aGoodHashIsKeptWithNoSlowCheck(): void
    {
        $inner = $this->createMock(PasswordHasherInterface::class);
        $inner->method('needsRehash')->willReturn(false);
        $inner->expects(self::never())->method('verify');
        $inner->expects(self::never())->method('hash');
        self::assertNull((new UnicodePasswordHasher($inner))->rehash('kept', self::ONE));

        $hasher = $this->hasher();
        self::assertNull($hasher->rehash($hasher->hash(self::ONE), self::TWO));
    }

    #[Test]
    public function aPasswordThatDoesNotFitAfterNfcKeepsItsOldHash(): void
    {
        $typed = str_repeat("\u{1D160}", 342);
        $old = $this->native()->hash($typed);

        self::assertTrue($this->hasher()->verify($old, $typed));
        self::assertNull($this->hasher()->rehash($old, $typed));
    }

    #[Test]
    public function thePasswordNeverGoesToATrace(): void
    {
        $seen = 0;

        foreach ((new ReflectionClass(UnicodePasswordHasher::class))->getMethods() as $method) {
            foreach ($method->getParameters() as $parameter) {
                if (in_array($parameter->getName(), ['plainPassword', 'password'], true)) {
                    self::assertCount(1, $parameter->getAttributes(SensitiveParameter::class), $method->getName());
                    ++$seen;
                }
            }
        }

        self::assertSame(6, $seen);
    }

    private function hasher(): UnicodePasswordHasher
    {
        return new UnicodePasswordHasher($this->native());
    }

    private function native(int $cost = 4): NativePasswordHasher
    {
        return new NativePasswordHasher(cost: $cost, algorithm: \PASSWORD_BCRYPT);
    }
}
