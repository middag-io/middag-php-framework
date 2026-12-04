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

use Symfony\Component\HttpFoundation\Request;

/**
 * The one detection of a JSON client.
 *
 * An Inertia visit is never JSON, whatever else the request says. Any other
 * request is JSON when it is XHR, when its preferred format is `json`
 * (`Accept`), or when the route's `_format` default is `json`. The access gate,
 * the exception renderer and the controller bases all call this method, so they
 * cannot disagree.
 *
 * @api
 */
final class ExpectsJson
{
    private function __construct() {}

    public static function check(Request $request): bool
    {
        if ($request->headers->has('X-Inertia')) {
            return false;
        }

        return $request->isXmlHttpRequest()
            || 'json' === $request->getPreferredFormat(null)
            || 'json' === $request->attributes->get('_format');
    }
}
