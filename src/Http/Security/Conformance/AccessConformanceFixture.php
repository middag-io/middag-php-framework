<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Security\Conformance;

use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\Security\AccessGate;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * What a host supplies to run the access conformance kit against its own ports.
 *
 * The kit is in `src/`, not in `autoload-dev`, so a host's test suite extends
 * one of its test cases. It needs PHPUnit only when a host extends it; the
 * framework itself never loads it at runtime.
 *
 * @api
 */
abstract class AccessConformanceFixture extends TestCase
{
    /**
     * The gate under test, built over the given ports. A `null` port is one
     * that is not bound. The access default must agree with the authenticator:
     * `RequireLogin` when one is bound, `Public` when none is.
     */
    abstract protected function createGate(
        ?AuthenticatorInterface $authenticator = null,
        ?CapabilityCheckerInterface $capabilities = null,
    ): AccessGate;

    /**
     * The host's own authenticator, the one {@see self::actAsUser()} drives.
     */
    abstract protected function authenticator(): AuthenticatorInterface;

    /**
     * The host's own capability checker, the one {@see self::actAsUser()} grants through.
     */
    abstract protected function capabilityChecker(): CapabilityCheckerInterface;

    /**
     * Make the current caller anonymous (no principal; a host guest is anonymous).
     */
    abstract protected function actAsAnonymous(): void;

    /**
     * Make the current caller the host's guest user, when the host has one.
     * A guest is not authenticated: the kit asserts it. The default is the
     * anonymous caller; a host with a real guest account overrides it to log
     * that account in.
     */
    protected function actAsGuest(): void
    {
        $this->actAsAnonymous();
    }

    /**
     * Make the current caller the user `$id`, granted exactly the given capability keys
     * in the system scope.
     *
     * @param list<string> $grantedKeys
     */
    abstract protected function actAsUser(int|string $id, array $grantedKeys = []): void;

    /**
     * Whether the host's user ids are integers. The default is true. A host
     * whose ids are only strings (a UUID store) overrides it to return false,
     * and the kit then drives {@see self::actAsUser()} with string ids only.
     */
    protected function supportsIntegerIds(): bool
    {
        return true;
    }

    /**
     * Whether the host's user ids are strings, a UUID or a numeric string. The
     * default is true. A host whose ids are only integers (a WordPress or Moodle
     * user table) overrides it to return false, and the kit then drives
     * {@see self::actAsUser()} with integer ids only. A host must support at
     * least one of the two types.
     */
    protected function supportsStringIds(): bool
    {
        return true;
    }

    /**
     * A requirement for the capability `$key`, as the host reads one from `#[Auth]`.
     * It states no scope of its own.
     */
    abstract protected function requirement(string $key): CapabilityRequirement;

    abstract protected function request(string $method): Request;
}
