<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Security;

use Middag\Framework\Exception\MiddagValidationException;
use Middag\Framework\Security\Contract\PasswordHasherInterface;
use SensitiveParameter;

/**
 * Default OSS password hasher backed by PHP's native `password_*` functions.
 *
 * Uses PASSWORD_DEFAULT, so the algorithm tracks PHP's current recommendation
 * (bcrypt today, Argon2 when the runtime promotes it) and existing hashes stay
 * verifiable across upgrades. A plaintext longer than
 * {@see PasswordHasherInterface::MAX_PASSWORD_LENGTH} bytes is refused by
 * `hash()` and never matches in `verify()`; there is no pre-hash, so bcrypt
 * reads only the first 72 bytes of a password. Host adapters may bind their own implementation
 * to reuse the platform's credential store / cost settings instead.
 *
 * @api
 */
final readonly class NativePasswordHasher implements PasswordHasherInterface
{
    public function hash(#[SensitiveParameter] string $plainPassword): string
    {
        if (strlen($plainPassword) > self::MAX_PASSWORD_LENGTH) {
            throw new MiddagValidationException('Invalid password.');
        }

        return password_hash($plainPassword, PASSWORD_DEFAULT);
    }

    public function verify(string $hashedPassword, #[SensitiveParameter] string $plainPassword): bool
    {
        // An empty/garbage hash can never match; password_verify already returns
        // false, but bail early to keep the contract obvious. An over-long
        // plaintext is refused before any hashing work, as in Symfony.
        if ($hashedPassword === '' || strlen($plainPassword) > self::MAX_PASSWORD_LENGTH) {
            return false;
        }

        return password_verify($plainPassword, $hashedPassword);
    }

    public function needsRehash(string $hashedPassword): bool
    {
        return password_needs_rehash($hashedPassword, PASSWORD_DEFAULT);
    }
}
