<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Module\Fixture;

use Middag\Framework\Kernel\Module\AbstractModule;

/**
 * Concrete AbstractModule fixture.
 *
 * Rooted in this Fixture/ directory, so AbstractModule::getPath() resolves
 * here and its namespace covers RecordingHooks.
 *
 * @internal
 */
final class TestableModule extends AbstractModule
{
    protected const MODULE_IDNUMBER = 'testable';
}
