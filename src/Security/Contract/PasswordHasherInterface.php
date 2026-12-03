<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Security\Contract;

use Middag\Framework\Exception\MiddagValidationException;
use Middag\Framework\Security\NativePasswordHasher;
use SensitiveParameter;

/**
 * Infrastructure port for password hashing, so domain/auth code depends on a
 * thin contract instead of calling a host or PHP hashing function directly.
 *
 * Deliberately NOT symfony/password-hasher: the framework declares the seam and
 * ships a PHP-native default; a host adapter may delegate to the platform's own
 * hasher (so credentials stay verifiable against existing host records). The
 * method signatures follow Symfony's `PasswordHasherInterface`: `verify()`
 * takes the stored hash first and the plaintext second, and a plaintext longer
 * than {@see self::MAX_PASSWORD_LENGTH} bytes is refused. Unlike Symfony, a
 * password is not pre-hashed before bcrypt, so hashes already stored stay
 * verifiable (bcrypt reads only the first 72 bytes).
 *
 * Default OSS impl: {@see NativePasswordHasher} (PHP `password_hash`).
 *
 * @api
 */
interface PasswordHasherInterface
{
    /**
     * The longest plaintext password accepted, in bytes, as in Symfony.
     */
    public const int MAX_PASSWORD_LENGTH = 4096;

    /**
     * Hash a plaintext password into a self-describing digest (algorithm, cost
     * and salt embedded), safe to persist.
     *
     * @throws MiddagValidationException when the plaintext is longer than {@see self::MAX_PASSWORD_LENGTH} bytes
     */
    public function hash(#[SensitiveParameter] string $plainPassword): string;

    /**
     * Verify a plaintext password against a previously stored hash, using a
     * constant-time comparison. The stored hash comes first, as in Symfony. A
     * plaintext longer than {@see self::MAX_PASSWORD_LENGTH} bytes never
     * matches.
     *
     * Both parameters are strings, so arguments passed in the wrong order
     * raise no error and simply never match. Passing them by name keeps the
     * order explicit:
     *
     * ```php
     * $hasher->verify(hashedPassword: $storedHash, plainPassword: $password);
     * ```
     */
    public function verify(string $hashedPassword, #[SensitiveParameter] string $plainPassword): bool;

    /**
     * True when the hash was produced with parameters weaker than the current
     * default and should be re-hashed on the next successful login.
     */
    public function needsRehash(string $hashedPassword): bool;
}
