<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Attribute;

use Attribute;

/**
 * Declares per-route middleware for a controller action.
 *
 * Applied to methods (per-action) or classes (default for all actions). Both
 * levels stack: class-level middleware run outermost, method-level innermost,
 * each in declaration order. The attribute is repeatable, so several
 * declarations accumulate. They also accumulate along the whole path, never
 * replace: class-level from the root ancestor down to the controller (traits
 * included, nested ones too), then method-level from the root ancestor's
 * declaration of the action down to the executed one (trait methods and
 * aliases included). The same id runs once, at its outermost position. A
 * middleware declared on a base controller therefore runs for its subclasses.
 * Declaring it on an interface is refused with a LogicException, and so is
 * declaring it on a closure handler (PHP accepts the target so the kernel can
 * refuse it with a message, instead of PHP's own target error).
 *
 * Each entry is a class-string of a service tagged `middag.route_middleware` (a
 * class that implements the contract is tagged automatically), found through a
 * locator: there is no `new` fallback. It MUST implement
 * {@see Middag\Framework\Http\Contract\RouteMiddlewareInterface}, whose two
 * phases run on `kernel.controller` (`before()`, after the access gate and
 * before the arguments are resolved, where a returned Response refuses the
 * request) and on `kernel.response` (`after()`, innermost first). The route
 * loader checks every entry when the routes load.
 *
 * ```php
 * #[Middleware(RateLimitMiddleware::class)]
 * public function store(): Response { ... }
 * ```
 *
 * @api
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::TARGET_CLASS | Attribute::TARGET_FUNCTION | Attribute::IS_REPEATABLE)]
final readonly class Middleware
{
    /** @var list<class-string> */
    public array $middleware;

    /**
     * @param class-string ...$middleware Route middleware classes, applied in order
     */
    public function __construct(string ...$middleware)
    {
        $this->middleware = array_values($middleware);
    }
}
