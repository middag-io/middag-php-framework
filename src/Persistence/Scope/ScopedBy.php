<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Persistence\Scope;

use Attribute;

/**
 * Declares global scopes on the model class itself, as
 * `Illuminate\Database\Eloquent\Attributes\ScopedBy`: a model cannot lose its
 * scope because a boot step did not run. Repeatable; inherited by subclasses.
 * Each class must implement {@see Scope} and be constructible without
 * arguments.
 *
 * @api
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final readonly class ScopedBy
{
    /** @var list<class-string<Scope>> */
    public array $classes;

    /**
     * @param class-string<Scope>|list<class-string<Scope>> $classes
     */
    public function __construct(array|string $classes)
    {
        $this->classes = is_string($classes) ? [$classes] : $classes;
    }
}
