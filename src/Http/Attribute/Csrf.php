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
use InvalidArgumentException;

/**
 * The CSRF declaration of a route (FW-021).
 *
 * - `#[Csrf(disabled: true)]` opts the route out of the CSRF step of the access
 *   gate (a webhook, a bearer-token API). It follows the path rule of
 *   `#[Auth(login: false)]`: it counts only in the body of the concrete
 *   controller class, on the class or on a method that class itself declares,
 *   or on the closure itself. An opt-out on an ancestor, in a trait or on an
 *   inherited method is ignored, so a descendant keeps its check.
 * - `#[Csrf(id: 'delete_user')]` makes the route check the token of that id.
 *   The id is read class first, method last, and the method wins. Without an
 *   id the route checks the component's default id: the host component name,
 *   or the application id of the standalone composition (FW-015, Component
 *   state); {@see self::DEFAULT_ID} only when the container knows neither.
 *
 * @api
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::TARGET_FUNCTION)]
final readonly class Csrf
{
    /** The token id of last resort, for a container that knows no component identity. */
    public const string DEFAULT_ID = 'middag';

    /**
     * @param null|string $id the token id; null is the component's default id
     */
    public function __construct(
        public ?string $id = null,
        public bool $disabled = false,
    ) {
        if ('' === $id) {
            throw new InvalidArgumentException('A CSRF token id cannot be empty.');
        }
    }
}
