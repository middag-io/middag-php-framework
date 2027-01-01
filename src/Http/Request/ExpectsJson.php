<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Request;

use Middag\Framework\Http\DefaultExceptionRenderer;
use Symfony\Component\HttpFoundation\Request;

/**
 * The one detection of a JSON client.
 *
 * An Inertia visit is never JSON, whatever else the request says. Any other
 * request is JSON when it is XHR, when it sends JSON (`Content-Type`), when it
 * asks for `application/problem+json`, when its preferred format is JSON or a
 * format built on it (`Accept`), or when the route's `_format` default is
 * `json`. A page of a browser does none of these by itself. The access gate,
 * the exception renderer and the controller bases all call this method, so they
 * cannot disagree.
 *
 * @api
 */
final class ExpectsJson
{
    /** The formats of `Request::getFormat()` whose body is JSON. */
    private const array JSON_FORMATS = ['json', 'jsonld', 'jsonapi', 'problem'];

    private function __construct() {}

    public static function check(Request $request): bool
    {
        if ($request->headers->has('X-Inertia')) {
            return false;
        }

        return $request->isXmlHttpRequest()
            || in_array($request->getContentTypeFormat(), self::JSON_FORMATS, true)
            || DefaultExceptionRenderer::wantsProblem($request)
            || in_array($request->getPreferredFormat(null), self::JSON_FORMATS, true)
            || 'json' === $request->attributes->get('_format');
    }
}
