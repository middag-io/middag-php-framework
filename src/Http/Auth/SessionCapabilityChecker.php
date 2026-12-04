<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Auth;

use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;

/**
 * The standalone capability checker: it reads the capability keys that
 * {@see AuthenticatorInterface::login()} stored under `attributes['capabilities']`.
 *
 * It grants a requirement only when the user is authenticated, the requirement
 * has a key, its scope resolves to `system`/0 and the key is in that list. It
 * denies everything it cannot evaluate: a requirement with only a definition
 * class, a scope on another level, a refused (`null`) scope, a capability the
 * session does not list.
 *
 * @api
 */
final readonly class SessionCapabilityChecker implements CapabilityCheckerInterface
{
    private const string SYSTEM_LEVEL = 'system';

    public function __construct(
        private AuthenticatorInterface $authenticator,
    ) {}

    public function isGranted(CapabilityRequirement $requirement): bool
    {
        if (!$this->authenticator->check()) {
            return false;
        }

        $key = $requirement->key();

        if (null === $key) {
            return false;
        }

        $scope = $requirement->scope();

        if (!$scope instanceof RequirementScope || self::SYSTEM_LEVEL !== $scope->context || 0 !== $scope->instanceId) {
            return false;
        }

        $record = $this->authenticator->user();
        $granted = is_array($record) && is_array($record['attributes'] ?? null)
            ? ($record['attributes']['capabilities'] ?? null)
            : null;

        return is_array($granted) && in_array($key, $granted, true);
    }
}
