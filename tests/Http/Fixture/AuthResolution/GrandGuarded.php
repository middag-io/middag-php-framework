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

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Controller\AbstractController;

/**
 * Top of a three-level chain, with login and a capability.
 *
 * @internal
 */
#[Auth(login: true, capabilities: ['grand:cap'])]
abstract class GrandGuarded extends AbstractController {}
