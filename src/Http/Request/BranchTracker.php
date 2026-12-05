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

use ReflectionMethod;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Records which branch of each `When` ran and which `AtLeastOneOf`
 * alternative passed, by property path, while the validator runs. The form
 * request validates an instrumented copy of its rules (see
 * {@see self::instrument()}) and then keeps only the keys of the branches
 * recorded here: a branch that did not run, or an alternative that failed,
 * validated nothing, so the keys only it declares never come back.
 *
 * The decision is the validator's own, made with the real execution context,
 * so an expression that reads `value`, `this` or `context` is never
 * evaluated a second time with different variables.
 *
 * @internal
 */
final class BranchTracker
{
    /** @var array<string, array<int|string, true>> */
    private array $taken = [];

    /**
     * A copy of the constraint in which every `When` branch ends with a marker
     * that records the branch, and every `AtLeastOneOf` alternative is
     * followed, in a `Sequentially`, by a marker that records it only when
     * the alternative passed. Leaf constraints are shared, never changed; a
     * tree with neither composite comes back as the same instance.
     */
    public function instrument(Constraint $constraint): Constraint
    {
        if ($constraint instanceof Assert\When) {
            return new Assert\When(
                expression: $constraint->expression,
                constraints: [...$this->instrumentAll($constraint->constraints), new TakenBranch($this, $constraint, 0)],
                values: $constraint->values,
                groups: $constraint->groups,
                payload: $constraint->payload,
                otherwise: [...$this->instrumentAll($constraint->otherwise), new TakenBranch($this, $constraint, 1)],
            );
        }

        if ($constraint instanceof Assert\AtLeastOneOf) {
            $copy = clone $constraint;
            $alternatives = [];

            foreach (self::listed($constraint->constraints) as $key => $alternative) {
                $alternatives[$key] = new Assert\Sequentially(
                    [$this->instrument($alternative), new TakenBranch($this, $constraint, $key)],
                    groups: $alternative->groups,
                );
            }

            $copy->constraints = $alternatives;

            return $copy;
        }

        if (!$constraint instanceof Assert\Composite) {
            return $constraint;
        }

        $copy = null;

        foreach ((array) (new ReflectionMethod($constraint, 'getCompositeOption'))->invoke($constraint) as $option) {
            $nested = $constraint->{$option};
            $instrumented = $nested instanceof Constraint ? $this->instrument($nested) : (is_array($nested) ? $this->instrumentAll($nested) : $nested);

            if ($instrumented !== $nested) {
                $copy ??= clone $constraint;
                $copy->{$option} = $instrumented;
            }
        }

        return $copy ?? $constraint;
    }

    /**
     * @internal called by {@see TakenBranchValidator}
     */
    public function record(Constraint $owner, string $path, int|string $branch): void
    {
        $this->taken[self::key($owner, $path)][$branch] = true;
    }

    /**
     * Whether the branch (`0` the `When` constraints, `1` its otherwise; the
     * key of an `AtLeastOneOf` alternative) ran, and passed for an
     * alternative, on the value at the property path.
     */
    public function took(Constraint $owner, string $path, int|string $branch): bool
    {
        return isset($this->taken[self::key($owner, $path)][$branch]);
    }

    /**
     * @param array<array-key, mixed>|Constraint $constraints
     *
     * @return array<array-key, mixed>
     */
    private function instrumentAll(array|Constraint $constraints): array
    {
        $instrumented = [];

        foreach (self::listed($constraints) as $key => $constraint) {
            $instrumented[$key] = $constraint instanceof Constraint ? $this->instrument($constraint) : $constraint;
        }

        return $instrumented;
    }

    /**
     * @param array<array-key, mixed>|Constraint $constraints
     *
     * @return array<array-key, mixed>
     */
    private static function listed(array|Constraint $constraints): array
    {
        return $constraints instanceof Constraint ? [$constraints] : $constraints;
    }

    private static function key(Constraint $owner, string $path): string
    {
        return spl_object_id($owner) . '@' . $path;
    }
}
