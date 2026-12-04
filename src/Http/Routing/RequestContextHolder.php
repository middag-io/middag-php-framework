<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Routing;

use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RequestContextAwareInterface;

/**
 * Holds the shared {@see RequestContext} behind Symfony's
 * {@see RequestContextAwareInterface}, so the locale listener can write the
 * request's `_locale` into the context the URL matcher and the URL generator
 * share.
 *
 * @internal
 */
final class RequestContextHolder implements RequestContextAwareInterface
{
    public function __construct(
        private RequestContext $context,
    ) {}

    public function setContext(RequestContext $context): void
    {
        $this->context = $context;
    }

    public function getContext(): RequestContext
    {
        return $this->context;
    }
}
