<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Tooling;

use Attribute;

/**
 * Marks a contract test as the proof of one public method. PHPUnit's
 * CoversMethod targets classes only, so the contract tests use this marker and
 * `PersistenceContractCoverageTest` reads it by reflection.
 *
 * @internal
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final readonly class ProvesMethod
{
    /**
     * @param class-string $class
     */
    public function __construct(
        public string $class,
        public string $method,
    ) {}
}
