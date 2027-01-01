<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Security;

use Normalizer;
use SensitiveParameter;
use Symfony\Component\PasswordHasher\Exception\InvalidPasswordException;
use Symfony\Component\PasswordHasher\Hasher\NativePasswordHasher;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;

/**
 * Makes and checks the hash of a password in one form of Unicode, NFC, so the same
 * letter typed in two keyboards is the same password: an "ã" may arrive as one
 * character, or as an "a" and a tilde.
 *
 * {@see self::verify()} tries the text as it was typed too, for a hash that was made
 * without NFC, here or in another system. {@see self::rehash()} answers the hash to
 * keep instead of that one. A wrong password costs two slow checks when the text is
 * not in NFC, and one when it is.
 *
 * It passes the work to `NativePasswordHasher`, or to the hasher that it receives.
 * Bytes that are not valid UTF-8 go on as they came.
 *
 * @api
 */
final readonly class UnicodePasswordHasher implements PasswordHasherInterface
{
    /** NFC makes a text up to three times smaller, so a longer one never fits. */
    private const int MAX_TYPED_LENGTH = 3 * self::MAX_PASSWORD_LENGTH;

    public function __construct(private PasswordHasherInterface $hasher = new NativePasswordHasher()) {}

    /**
     * @throws InvalidPasswordException when the password in NFC has more than 4096 bytes
     */
    public function hash(#[SensitiveParameter] string $plainPassword): string
    {
        $password = self::normalize($plainPassword);

        if (!self::fits($password)) {
            throw new InvalidPasswordException('Password too long.');
        }

        return $this->hasher->hash($password);
    }

    public function verify(string $hashedPassword, #[SensitiveParameter] string $plainPassword): bool
    {
        $password = self::normalize($plainPassword);

        return $this->opens($hashedPassword, $password)
            || ($password !== $plainPassword && $this->opens($hashedPassword, $plainPassword));
    }

    public function needsRehash(string $hashedPassword): bool
    {
        return $this->hasher->needsRehash($hashedPassword);
    }

    /**
     * The hash to keep instead of `$hashedPassword`, or null when there is nothing to
     * keep: the one that is kept is good, or the password does not open it. So null
     * does not say that the password is right; only {@see self::verify()} does.
     *
     * Save it only over the hash that was checked (`... SET hash = :new WHERE id = :id
     * AND hash = :old`), or a sign-in at the same time as a change of password puts
     * the old password back.
     */
    public function rehash(string $hashedPassword, #[SensitiveParameter] string $plainPassword): ?string
    {
        $password = self::normalize($plainPassword);
        $changed = $this->needsRehash($hashedPassword);

        if (!self::fits($password) || ($password === $plainPassword && !$changed)) {
            return null;
        }

        if ($this->opens($hashedPassword, $password)) {
            return $changed ? $this->hasher->hash($password) : null;
        }

        return $password !== $plainPassword && $this->opens($hashedPassword, $plainPassword) ? $this->hasher->hash($password) : null;
    }

    /**
     * The text whose bytes are counted and hashed. One that is not valid UTF-8, or
     * that is too long to fit in any form, comes back as it is.
     *
     * @internal the form counts the same text
     */
    public static function normalize(#[SensitiveParameter] string $password): string
    {
        if (\strlen($password) > self::MAX_TYPED_LENGTH) {
            return $password;
        }

        $normalized = Normalizer::normalize($password, Normalizer::FORM_C);

        return $normalized === false ? $password : $normalized;
    }

    private function opens(string $hashedPassword, #[SensitiveParameter] string $password): bool
    {
        return self::fits($password) && $this->hasher->verify($hashedPassword, $password);
    }

    private static function fits(#[SensitiveParameter] string $password): bool
    {
        return \strlen($password) <= self::MAX_PASSWORD_LENGTH;
    }
}
