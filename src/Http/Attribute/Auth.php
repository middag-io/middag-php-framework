<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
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
 * PHP does not inherit attributes, so the kernel collects every #[Auth] on the
 * action's effective path: the executed method and its prototypes (the same
 * method on each ancestor and in each trait, aliases included), the concrete
 * class, its ancestors, and the traits of all of them, nested traits included.
 *
 * - Protection is joined: login is required if any declaration requires it;
 *   capabilities and requirements are the union of all declarations. Each
 *   requirement carries the scope of the declaration that brought it in
 *   `declarationScope()` (the `context` and `instanceId` that declaration set,
 *   null where it set none), apart from the options the requirement states,
 *   so an ancestor's capability keeps its scope. The joined
 *   `context` and `instanceId` (the string surface) come from the nearest
 *   declaration that sets them, so the string surface is exact only when every
 *   declaration on the path shares one scope: adapters should read the
 *   requirements. A nearer #[Auth] never erases an ancestor's capability.
 * - Opt-out (`login: false`) counts only when declared in the body of the
 *   concrete controller class: on the class, or on a method that class itself
 *   declares. On the executed method it wins outright; on the class it wins
 *   only when no declaration of the action (the executed method or any of its
 *   prototypes) protects it. An opt-out on an ancestor, in a trait, or on an
 *   inherited method is ignored.
 * - Declaring #[Auth] on an interface is refused with a LogicException.
 *
 * Only controllers (ControllerInterface, invokable ones included) pass the
 * #[Auth] gate. A controller class the container does not hold is built only
 * when its constructor has no parameters; otherwise it must be registered. A
 * handler that is not a controller and declares #[Auth] is refused. A
 * first-class callable of a controller action (`$controller->act(...)`,
 * `Closure::fromCallable()`, actions answered by `__call` included) is routed as
 * that controller action. A named closure of a static controller action
 * (`__callStatic` included) or of a handler under #[Auth] is refused, and so is a
 * closure that declares #[Auth] or #[Middleware] itself: closures are not
 * gated. Anonymous closures are not read, so only route middleware protects them.
 * The exception fails closed: an anonymous closure defined inside a controller
 * whose `__call` (or `__callStatic`) answers the name `{closure}` counts as
 * named, so it goes through that controller's gate.
 *
 * Platform adapters should prefer `requirements` for rich authorization data.
 * The `capabilities`, `context`, and `instanceId` fields are the string
 * surface: a first-class path for consumers that pass bare permission strings.
 *
 * @api
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::TARGET_FUNCTION | Attribute::IS_REPEATABLE)]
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
