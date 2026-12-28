<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Fixture\UserContext;

use LogicException;
use Middag\Framework\Bus\Context\Impersonation;
use Middag\Framework\Bus\Contract\UserContextResolverInterface;

/**
 * A resolver that cannot be built, like one over a session the CLI refuses.
 */
final class ThrowingUserContextResolver implements UserContextResolverInterface
{
    public function __construct()
    {
        throw new LogicException('This resolver cannot be built here.');
    }

    public function getCurrentUserId(): int|string|null
    {
        return null;
    }

    public function getImpersonation(): ?Impersonation
    {
        return null;
    }
}
