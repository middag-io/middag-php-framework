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

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PasswordHasher\Exception\InvalidPasswordException;
use Symfony\Component\PasswordHasher\Hasher\NativePasswordHasher;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Validation;

/**
 * FW-023: the 4096-byte limit. The hasher counts bytes, so a form field that
 * must give a 422 instead of an exception counts bytes too.
 *
 * @internal
 */
#[CoversNothing]
final class PasswordLengthLimitTest extends TestCase
{
    #[Test]
    public function hashThrowsAboveTheLimitAndVerifyIsFalse(): void
    {
        $hasher = new NativePasswordHasher(cost: 4);
        $max = PasswordHasherInterface::MAX_PASSWORD_LENGTH;

        $atLimit = str_repeat('a', $max);
        self::assertTrue($hasher->verify($hasher->hash($atLimit), $atLimit));

        $tooLong = str_repeat('a', $max + 1);

        try {
            $hasher->hash($tooLong);
            self::fail('hash() must throw above the limit');
        } catch (InvalidPasswordException) {
            // expected
        }

        self::assertFalse($hasher->verify(password_hash('a', \PASSWORD_BCRYPT, ['cost' => 4]), $tooLong));
        self::assertFalse($hasher->verify($hasher->hash($atLimit), $tooLong));
    }

    #[Test]
    public function aByteCountedLengthConstraintGivesA422InsteadOfAnException(): void
    {
        $validator = Validation::createValidator();
        $constraint = new Length(max: PasswordHasherInterface::MAX_PASSWORD_LENGTH, countUnit: Length::COUNT_BYTES);

        // 2049 x "é" = 2049 codepoints but 4098 bytes: under the limit by
        // codepoints, over it by bytes.
        $multibyte = str_repeat('é', 2049);
        self::assertLessThan(PasswordHasherInterface::MAX_PASSWORD_LENGTH, mb_strlen($multibyte));
        self::assertGreaterThan(PasswordHasherInterface::MAX_PASSWORD_LENGTH, strlen($multibyte));

        self::assertCount(1, $validator->validate($multibyte, [$constraint]), 'bytes counted: a violation (422)');
        self::assertCount(0, $validator->validate($multibyte, [new Length(max: PasswordHasherInterface::MAX_PASSWORD_LENGTH)]), 'codepoints counted: passes the 422 and would then throw');
        self::assertCount(0, $validator->validate(str_repeat('é', 2048), [$constraint, new NotBlank()]));

        // The violation is the only thing that stands between this input and an exception.
        $this->expectException(InvalidPasswordException::class);
        (new NativePasswordHasher(cost: 4))->hash($multibyte);
    }
}
