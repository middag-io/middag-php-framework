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
 * Parent that requires login and a capability, in the course context.
 *
 * @internal
 */
#[Auth(login: true, capabilities: ['parent:cap'], context: 'course', instanceId: 5)]
abstract class CapParent extends AbstractController {}
