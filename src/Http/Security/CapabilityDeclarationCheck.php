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

use LogicException;
use Middag\Framework\Http\Contract\DeclaresCapabilitiesInterface;

/**
 * Stops the start when a route requires a capability that nobody declares.
 *
 * The access configuration pass gives it what the routes require and makes it
 * the configurator of the HTTP kernel service, in the `dev` and `test`
 * environments only. It therefore runs once, when the kernel is built, on every
 * host and also over a dumped container, with no request and no user.
 *
 * @internal
 */
final readonly class CapabilityDeclarationCheck
{
    /**
     * @param object                      $checker  the bound capability checker
     * @param list<array{string, string}> $required the route as the error names it, and the key it requires
     */
    public function __construct(
        private object $checker,
        private array $required,
    ) {}

    /**
     * @throws LogicException naming every route whose capability is not declared, and the key
     */
    public function verify(): void
    {
        if (!$this->checker instanceof DeclaresCapabilitiesInterface) {
            return;
        }

        $undeclared = [];

        foreach ($this->required as [$route, $capability]) {
            if (!$this->checker->declares($capability)) {
                $undeclared[] = sprintf('- %s requires "%s"', $route, $capability);
            }
        }

        if ([] !== $undeclared) {
            throw new LogicException(sprintf("A capability that a route requires is not declared:\n%s\nDeclare it, or correct the key in #[Auth]. In production the page is refused.", implode("\n", $undeclared)));
        }
    }
}
