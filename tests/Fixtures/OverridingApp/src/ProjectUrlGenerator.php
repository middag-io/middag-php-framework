<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\OverridingApp\src;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Routing\Generator\UrlGenerator;

/**
 * The project's URL generator.
 *
 * @internal
 */
#[Exclude]
final class ProjectUrlGenerator extends UrlGenerator {}
