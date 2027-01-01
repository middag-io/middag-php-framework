<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Fixture\UserContext;

use Middag\Framework\Bus\Context\Impersonation;
use Middag\Framework\Bus\Contract\UserContextResolverInterface;
use RuntimeException;

/**
 * A resolver whose answer a test sets, that counts the calls and can throw.
 */
final class SettableUserContextResolver implements UserContextResolverInterface
{
    public int|string|null $userId = null;

    public ?Impersonation $impersonation = null;

    public int $calls = 0;

    public bool $fails = false;

    public function getCurrentUserId(): int|string|null
    {
        ++$this->calls;

        if ($this->fails) {
            throw new RuntimeException('The user store is unreachable.');
        }

        return $this->userId;
    }

    public function getImpersonation(): ?Impersonation
    {
        return $this->impersonation;
    }
}
