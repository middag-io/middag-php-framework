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
use LogicException;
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
 * - A target that opts out (`login: false`) declares nothing else: an opt-out
 *   with capabilities or requirements, in one attribute or in two on one target,
 *   is refused with a LogicException, because the capability would otherwise be
 *   dropped without a word.
 *
 * Any callable the route resolves is read, so a handler needs no interface to be
 * gated. A first-class callable of a controller action (`$controller->act(...)`,
 * `Closure::fromCallable()`, actions answered by `__call` included, and a static
 * action read through the class it is called on) is read as that controller
 * action. An invokable object is read as its `__invoke` action. An anonymous
 * closure, or a function, is read from its own attributes only: it inherits
 * nothing from the class around it, and when it declares nothing the access
 * default decides (login is required when an authenticator is bound).
 *
 * The gate decides after the kernel has resolved the controller, so the
 * constructor of a controller and of the services it takes runs even for a
 * caller who is then refused: keep them free of work with effects.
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
     *
     * @throws LogicException when `login` is false and a capability or requirement is declared
     */
    public function __construct(
        public bool $login = true,
        array $capabilities = [],
        public string $context = 'system',
        public int $instanceId = 0,
        array $requirements = [],
    ) {
        $this->requirements = CapabilityRequirement::listFrom([...$capabilities, ...$requirements]);

        if (!$login && [] !== $this->requirements) {
            throw new LogicException('#[Auth(login: false)] opens the route to everyone, so it cannot also declare capabilities or requirements: drop one of them.');
        }

        $this->capabilities = array_values(array_filter(
            array_map(
                static fn (CapabilityRequirement $requirement): ?string => $requirement->key(),
                $this->requirements,
            ),
            static fn (?string $capability): bool => $capability !== null,
        ));
    }
}
