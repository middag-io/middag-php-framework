<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Auth;

use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\Contract\CapabilitySourceInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use WeakMap;

/**
 * The standalone capability checker: it asks the {@see CapabilitySourceInterface}
 * of the application for the capabilities of the person who signed in.
 *
 * It grants a requirement only when the user is authenticated, the requirement
 * has a key, its scope resolves to `system`/0 and the source gives that key. It
 * denies everything it cannot evaluate: a requirement with only a definition
 * class, a scope on another level, a refused (`null`) scope, a capability the
 * source does not give.
 *
 * The source is read once in each main request; with no request, or no request
 * stack, at each call. An error of the source propagates, and the access gate
 * logs it and refuses. What `login()` received under `attributes['capabilities']`
 * is data for the screen: it grants nothing.
 *
 * @api
 */
final readonly class SessionCapabilityChecker implements CapabilityCheckerInterface
{
    private const string SYSTEM_LEVEL = 'system';

    /** @var WeakMap<Request, array<int|string, list<string>>> the capabilities of each person, as this request read them */
    private WeakMap $capabilitiesRead;

    public function __construct(
        private AuthenticatorInterface $authenticator,
        private CapabilitySourceInterface $source,
        private ?RequestStack $requestStack = null,
    ) {
        $this->capabilitiesRead = new WeakMap();
    }

    public function isGranted(CapabilityRequirement $requirement): bool
    {
        if (!$this->authenticator->check()) {
            return false;
        }

        $userId = $this->authenticator->id();
        $key = $requirement->key();

        if (null === $userId || null === $key) {
            return false;
        }

        $scope = $requirement->scope();

        if (!$scope instanceof RequirementScope || self::SYSTEM_LEVEL !== $scope->context || 0 !== $scope->instanceId) {
            return false;
        }

        return in_array($key, $this->capabilitiesOf($userId), true);
    }

    /**
     * @return list<string>
     */
    private function capabilitiesOf(int|string $userId): array
    {
        $request = $this->requestStack?->getMainRequest();

        if (!$request instanceof Request) {
            return $this->source->capabilitiesOf($userId);
        }

        $read = $this->capabilitiesRead[$request] ?? [];

        if (!isset($read[$userId])) {
            $read[$userId] = $this->source->capabilitiesOf($userId);
            $this->capabilitiesRead[$request] = $read;
        }

        return $read[$userId];
    }
}
