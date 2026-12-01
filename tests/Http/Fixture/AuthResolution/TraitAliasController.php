<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      Michael Meneses <michael@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Fixture\AuthResolution;

use Middag\Framework\Http\Controller\AbstractController;

/**
 * Exposes the trait's guarded method under an alias.
 *
 * @internal
 */
final class TraitAliasController extends AbstractController
{
    use GuardedActionTrait {
        original as aliased;
    }
}
