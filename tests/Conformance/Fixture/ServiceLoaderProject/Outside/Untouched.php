<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Fixture\ServiceLoaderProject\Outside;

/**
 * A class outside the directory the loader scans: discovery must leave it out
 * of the container.
 *
 * @internal
 */
final class Untouched {}
