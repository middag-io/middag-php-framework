<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Security;

use InvalidArgumentException;
use Middag\Framework\Http\Attribute\Csrf;
use Middag\Framework\Http\Auth\CapabilityRequirement;

/**
 * The access an action declares, after the path rules of
 * {@see AccessRequirementReader}: whether login is required, the capability
 * requirements (each with the scope of the declaration that brought it) and
 * where the access comes from.
 *
 * @api
 */
final readonly class AccessRequirements
{
    /**
     * @param list<CapabilityRequirement> $requirements every one must be granted (AND)
     */
    public function __construct(
        public bool $login,
        public array $requirements,
        public AccessSource $source,
        public bool $csrfExempt = false,
        public string $csrfTokenId = Csrf::DEFAULT_ID,
    ) {
        if (AccessSource::Declared !== $source && ($login || [] !== $requirements)) {
            throw new InvalidArgumentException('Only declared access carries a login flag or capability requirements.');
        }

        if (AccessSource::Declared === $source && !$login) {
            throw new InvalidArgumentException('Declared access always requires login; a public route is an opt-out.');
        }
    }

    /**
     * The same access with the CSRF declaration of the route.
     */
    public function withCsrf(bool $exempt, string $tokenId): self
    {
        return new self($this->login, $this->requirements, $this->source, $exempt, $tokenId);
    }

    public static function undeclared(): self
    {
        return new self(false, [], AccessSource::Undeclared);
    }

    public static function optOut(): self
    {
        return new self(false, [], AccessSource::OptOut);
    }

    /**
     * The capability keys of the requirements that carry one.
     *
     * @return list<string>
     */
    public function capabilityKeys(): array
    {
        $keys = [];

        foreach ($this->requirements as $requirement) {
            $key = $requirement->key();

            if (null !== $key) {
                $keys[] = $key;
            }
        }

        return $keys;
    }
}
