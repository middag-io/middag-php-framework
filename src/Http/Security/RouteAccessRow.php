<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Security;

/**
 * One route in the {@see RouteAccessReport}: what it answers today.
 *
 * `access` is `public`, `login`, `login+capability` or `unreadable` (the action
 * of the route could not be read). `source` is `declared` (an `#[Auth]`),
 * `opt-out` (`#[Auth(login: false)]`), `default` (no declaration: the access
 * default decides) or `unreadable`.
 *
 * @api
 */
final readonly class RouteAccessRow
{
    /** The route's CSRF token is checked by the gate. */
    public const string CSRF_CHECKED = 'checked';

    /** The route opted out with `#[Csrf(disabled: true)]`. */
    public const string CSRF_EXEMPT = 'exempt';

    /** No CSRF step applies: no authenticator and no session is bound. */
    public const string CSRF_NONE = 'none';

    /**
     * @param list<string> $methods
     * @param list<string> $capabilities
     */
    public function __construct(
        public string $name,
        public string $path,
        public array $methods,
        public string $action,
        public string $access,
        public string $source,
        public array $capabilities,
        public string $csrf = self::CSRF_NONE,
    ) {}

    /**
     * Whether the access of the route comes from the default alone, so it
     * changes when an authenticator is bound.
     */
    public function dependsOnTheDefault(): bool
    {
        return 'default' === $this->source;
    }

    public function isCsrfExempt(): bool
    {
        return self::CSRF_EXEMPT === $this->csrf;
    }

    /**
     * @return array{name: string, path: string, methods: list<string>, action: string, access: string, source: string, capabilities: list<string>, csrf: string}
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'path' => $this->path,
            'methods' => $this->methods,
            'action' => $this->action,
            'access' => $this->access,
            'source' => $this->source,
            'capabilities' => $this->capabilities,
            'csrf' => $this->csrf,
        ];
    }
}
