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
 * The access conformance kit run against a host that declares integer user ids
 * only. The host casts every id to an integer, as a WordPress or Moodle user table does, so the id type
 * clause passes only because it drives the host with integer ids alone.
 *
 * @internal
 */
#[CoversNothing]
final class AccessIntegerIdsOnlyTest extends AccessConformanceTestCase
{
    use StandaloneAccessPorts {
        actAsUser as private standaloneActAsUser;
    }

    protected function actAsUser(int|string $id, array $grantedKeys = []): void
    {
        $this->standaloneActAsUser((int) $id, $grantedKeys);
    }

    protected function supportsStringIds(): bool
    {
        return false;
    }
}
