<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      Michael Meneses <michael@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Attribute;

use Attribute;
use Middag\Framework\Http\Auth\CapabilityReference;
use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\Contract\CapabilityDefinitionInterface;

/**
 * Declares authentication and authorization requirements for a controller action.
 *
 * Applied to methods (per-action) or classes (default for all actions).
 * Method-level takes precedence over class-level. PHP does not inherit
 * attributes, so the kernel resolves them across the controller's ancestry, and
 * only protection inherits:
 * - the executed method (the controller's own, or a parent's it does not
 *   override) and the concrete controller class: any declaration applies,
 *   `login: false` included;
 * - the same method on the ancestors it overrides, the concrete class's traits,
 *   and each parent class and its traits: only a protecting declaration
 *   (`login: true`) carries over. An ancestor's opt-out never does.
 * A subclass therefore weakens an inherited requirement only explicitly, on its
 * own class or on the executed method. Declaring #[Auth] on an interface is
 * refused with a LogicException.
 *
 * Only controller instances (ControllerInterface) pass the #[Auth] gate. A
 * handler that is not a controller and declares #[Auth] is refused; closures and
 * invokable handlers are not read at all, so only route middleware protects them.
 *
 * Platform adapters should prefer `requirements` for rich authorization data.
 * The `capabilities`, `context`, and `instanceId` fields are the string
 * surface: a first-class path for consumers that pass bare permission strings.
 *
 * @api
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::TARGET_CLASS)]
final readonly class Auth
{
    /**
     * @var list<string>
     */
    public array $capabilities;

    /**
     * @var list<CapabilityRequirement>
     */
    public array $requirements;

    /**
     * @param bool                                                                                                                             $login        Whether authentication is required
     * @param list<CapabilityDefinitionInterface|CapabilityReference|CapabilityRequirement|string>                                             $capabilities String-surface capability list; bare permission strings are first-class
     * @param string                                                                                                                           $context      Context type applied to string capability checks
     * @param int                                                                                                                              $instanceId   Instance ID for non-global context scopes
     * @param list<CapabilityDefinitionInterface|CapabilityReference|CapabilityRequirement|class-string<CapabilityDefinitionInterface>|string> $requirements Rich requirements adapters can resolve without string-only loss
     */
    public function __construct(
        public bool $login = true,
        array $capabilities = [],
        public string $context = 'system',
        public int $instanceId = 0,
        array $requirements = [],
    ) {
        $this->requirements = CapabilityRequirement::listFrom([...$capabilities, ...$requirements]);
        $this->capabilities = array_values(array_filter(
            array_map(
                static fn (CapabilityRequirement $requirement): ?string => $requirement->key(),
                $this->requirements,
            ),
            static fn (?string $capability): bool => $capability !== null,
        ));
    }
}
