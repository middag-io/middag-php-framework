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
     * The CSRF token id has no default: a caller that builds the requirements
     * by hand passes the component's id (the reader's
     * {@see AccessRequirementReader::defaultCsrfTokenId()}), so a request it
     * answers checks the same token as a matched route of the component.
     *
     * @param list<CapabilityRequirement> $requirements every one must be granted (AND)
     *
     * @throws InvalidArgumentException when the token id is empty, or the access is inconsistent
     */
    public function __construct(
        public bool $login,
        public array $requirements,
        public AccessSource $source,
        public bool $csrfExempt,
        public string $csrfTokenId,
    ) {
        if ('' === $csrfTokenId) {
            throw new InvalidArgumentException("The CSRF token id is empty; pass the component's id.");
        }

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

    /**
     * An action that declares no access, checking the CSRF token of `$csrfTokenId`.
     */
    public static function undeclared(string $csrfTokenId): self
    {
        return new self(false, [], AccessSource::Undeclared, false, $csrfTokenId);
    }

    /**
     * A public action (`#[Auth(login: false)]`), checking the CSRF token of `$csrfTokenId`.
     */
    public static function optOut(string $csrfTokenId): self
    {
        return new self(false, [], AccessSource::OptOut, false, $csrfTokenId);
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
