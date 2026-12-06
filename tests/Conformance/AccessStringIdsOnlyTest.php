<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance;

use Middag\Framework\Http\Security\Conformance\AccessConformanceTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * The access conformance kit run against a host that declares string user ids
 * only. The host casts every id to a string, as a UUID store does, so the id type
 * clause passes only because it drives the host with string ids alone.
 *
 * @internal
 */
#[CoversNothing]
final class AccessStringIdsOnlyTest extends AccessConformanceTestCase
{
    use StandaloneAccessPorts {
        actAsUser as private standaloneActAsUser;
    }

    protected function actAsUser(int|string $id, array $grantedKeys = []): void
    {
        $this->standaloneActAsUser((string) $id, $grantedKeys);
    }

    protected function supportsIntegerIds(): bool
    {
        return false;
    }
}
