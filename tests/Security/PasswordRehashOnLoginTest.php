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
use Symfony\Component\PasswordHasher\Hasher\NativePasswordHasher;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;

/**
 * FW-023: the login recipe. After a successful verify(), needsRehash() tells
 * the authenticator to store a new hash. The framework ships no credential
 * authenticator (SessionAuthenticator keeps no password logic), so the recipe
 * runs here over the Symfony contract, the way a host or the demo applies it.
 *
 * @internal
 */
#[CoversNothing]
final class PasswordRehashOnLoginTest extends TestCase
{
    #[Test]
    public function aSuccessfulLoginUpgradesAWeakHash(): void
    {
        $stored = (new NativePasswordHasher(cost: 4))->hash('secret');
        $current = new NativePasswordHasher(cost: 5);
        $before = $stored;

        self::assertTrue($this->login($current, $stored, 'secret'));

        self::assertNotSame($before, $stored, 'the weak hash was replaced');
        self::assertFalse($current->needsRehash($stored));
        self::assertTrue($current->verify($stored, 'secret'), 'the new hash still verifies');
    }

    #[Test]
    public function aFailedLoginNeverRewritesTheStoredHash(): void
    {
        $stored = (new NativePasswordHasher(cost: 4))->hash('secret');
        $before = $stored;

        self::assertFalse($this->login(new NativePasswordHasher(cost: 5), $stored, 'wrong'));
        self::assertSame($before, $stored);
    }

    #[Test]
    public function aCurrentHashIsLeftAlone(): void
    {
        $hasher = new NativePasswordHasher(cost: 4);
        $stored = $hasher->hash('secret');
        $before = $stored;

        self::assertTrue($this->login($hasher, $stored, 'secret'));
        self::assertSame($before, $stored);
    }

    /**
     * The documented login step: verify, then rehash when the stored hash is weak.
     */
    private function login(PasswordHasherInterface $hasher, string &$stored, string $plain): bool
    {
        if (!$hasher->verify($stored, $plain)) {
            return false;
        }

        if ($hasher->needsRehash($stored)) {
            $stored = $hasher->hash($plain);
        }

        return true;
    }
}
