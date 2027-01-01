<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance;

use Middag\Framework\Http\Contract\SessionGenerationStoreInterface;
use Middag\Framework\Http\Security\Conformance\AccessConformanceTestCase;

/**
 * The access conformance kit run against the standalone ports with no store of
 * session generations: the authenticator cannot end sessions, and says so.
 *
 * @internal
 */
final class AccessWithoutEndingSessionsTest extends AccessConformanceTestCase
{
    use StandaloneAccessPorts;

    protected function generations(): ?SessionGenerationStoreInterface
    {
        return null;
    }

    protected function supportsEndingSessions(): bool
    {
        return false;
    }
}
