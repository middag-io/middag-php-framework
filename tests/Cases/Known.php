<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases;

/**
 * A case that is known not to pass, with the reason, and with where: every field
 * of a step that is not here is checked as in a case that passes.
 */
final readonly class Known
{
    /**
     * @param array<int, list<string>> $differs the fields that are not as the case says, by the number of the step,
     *                                          from 1; what a case leaves behind is the step after the last one
     * @param list<int>                $notRun  the steps that nobody runs here, so nothing tells when they start to
     *                                          pass: the reason says who answers them
     */
    public function __construct(public Outcome $outcome, public string $reason, public array $differs = [], public array $notRun = []) {}
}
