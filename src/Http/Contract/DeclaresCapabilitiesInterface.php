<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Contract;

/**
 * Says which capabilities the code declares. Optional: a
 * {@see CapabilityCheckerInterface} implements it too when it can tell a
 * capability that nobody declares from one that the person does not have.
 *
 * In the `dev` and `test` environments, a route whose capability is not
 * declared stops the start, with an error that names each route and its key.
 * In production only that page is refused, with a warning in the log. A
 * checker without this interface changes nothing: the unknown capability is
 * refused when somebody asks for it.
 *
 * @api
 */
interface DeclaresCapabilitiesInterface
{
    /**
     * Whether something declares this capability.
     *
     * It is asked when the application starts, so it needs no request and no
     * user, and says nothing about who has the capability. The key is the one
     * of the `#[Auth]`.
     *
     * In doubt, answer true. On a host such as Moodle or WordPress, the
     * capability can belong to another plugin, which may load later or not be
     * installed here. Answer false only for a key that certainly does not
     * exist.
     */
    public function declares(string $capability): bool;
}
