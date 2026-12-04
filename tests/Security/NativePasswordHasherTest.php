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

use Middag\Framework\Exception\MiddagValidationException;
use Middag\Framework\Security\Contract\PasswordHasherInterface;
use Middag\Framework\Security\NativePasswordHasher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SensitiveParameter;

/**
 * @internal
 */
#[CoversClass(NativePasswordHasher::class)]
final class NativePasswordHasherTest extends TestCase
{
    public function testHashIsVerifiableAndNotPlaintext(): void
    {
        $hasher = new NativePasswordHasher();

        self::assertInstanceOf(PasswordHasherInterface::class, $hasher);

        $hash = $hasher->hash('correct horse battery staple');

        self::assertNotSame('correct horse battery staple', $hash);
        self::assertTrue($hasher->verify($hash, 'correct horse battery staple'));
    }

    public function testVerifyRejectsWrongPassword(): void
    {
        $hasher = new NativePasswordHasher();
        $hash = $hasher->hash('s3cret');

        self::assertFalse($hasher->verify($hash, 'wrong'));
    }

    public function testVerifyRejectsEmptyHash(): void
    {
        $hasher = new NativePasswordHasher();

        self::assertFalse($hasher->verify('', 'anything'));
    }

    public function testHashesAreSaltedSoSamePasswordDiffers(): void
    {
        $hasher = new NativePasswordHasher();

        self::assertNotSame($hasher->hash('same'), $hasher->hash('same'));
    }

    public function testFreshDefaultHashDoesNotNeedRehash(): void
    {
        $hasher = new NativePasswordHasher();
        $hash = $hasher->hash('s3cret');

        self::assertFalse($hasher->needsRehash($hash));
    }

    public function testVerifyTakesTheStoredHashFirstAsInSymfony(): void
    {
        $hasher = new NativePasswordHasher();
        $hash = $hasher->hash('s3cret');

        self::assertTrue($hasher->verify(hashedPassword: $hash, plainPassword: 's3cret'));
        self::assertFalse($hasher->verify('s3cret', $hash), 'swapped arguments never match');
    }

    public function testPasswordAtTheLengthLimitIsHashedAndVerified(): void
    {
        $hasher = new NativePasswordHasher();
        $password = str_repeat('a', PasswordHasherInterface::MAX_PASSWORD_LENGTH);

        self::assertSame(4096, PasswordHasherInterface::MAX_PASSWORD_LENGTH);
        self::assertTrue($hasher->verify($hasher->hash($password), $password));
    }

    public function testHashRefusesAPasswordOverTheLengthLimit(): void
    {
        $hasher = new NativePasswordHasher();

        $this->expectException(MiddagValidationException::class);

        $hasher->hash(str_repeat('a', PasswordHasherInterface::MAX_PASSWORD_LENGTH + 1));
    }

    public function testVerifyRejectsAPasswordOverTheLengthLimit(): void
    {
        $hasher = new NativePasswordHasher();
        $password = str_repeat('a', PasswordHasherInterface::MAX_PASSWORD_LENGTH);
        $hash = $hasher->hash($password);

        // bcrypt reads only the first 72 bytes, so without the limit this would match.
        self::assertFalse($hasher->verify($hash, $password . 'a'));
    }

    public function testPasswordIsNotPreHashedSoStoredHashesStayVerifiable(): void
    {
        $hasher = new NativePasswordHasher();
        $password = str_repeat('b', 100);
        $stored = password_hash($password, PASSWORD_DEFAULT);

        self::assertTrue($hasher->verify($stored, $password));
    }

    public function testPasswordParametersAreSensitive(): void
    {
        foreach ([PasswordHasherInterface::class, NativePasswordHasher::class] as $type) {
            foreach (['hash' => 'plainPassword', 'verify' => 'plainPassword'] as $method => $name) {
                $parameter = null;

                foreach ((new ReflectionMethod($type, $method))->getParameters() as $candidate) {
                    if ($candidate->getName() === $name) {
                        $parameter = $candidate;
                    }
                }

                self::assertNotNull($parameter, $type . '::' . $method . ' has $' . $name);
                self::assertCount(1, $parameter->getAttributes(SensitiveParameter::class), $type . '::' . $method . '($' . $name . ') is sensitive');
            }
        }
    }
}
