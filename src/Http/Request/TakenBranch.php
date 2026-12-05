<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Request;

use Symfony\Component\Validator\Constraint;

/**
 * The marker {@see BranchTracker} puts at the end of a branch: validating it
 * records that the branch ran on the value at the current property path. It
 * never adds a violation.
 *
 * @internal
 */
final class TakenBranch extends Constraint
{
    public function __construct(
        public readonly BranchTracker $tracker,
        public readonly Constraint $owner,
        public readonly int|string $branch,
    ) {
        parent::__construct();
    }

    public function validatedBy(): string
    {
        return TakenBranchValidator::class;
    }
}
