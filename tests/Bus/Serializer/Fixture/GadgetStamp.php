<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Serializer\Fixture;

use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * A stamp outside the closed list that says so when it is instantiated.
 *
 * @internal
 */
final readonly class GadgetStamp implements StampInterface
{
    public function __construct(public string $note = '')
    {
        SerializerProbe::$events[] = 'stamp:construct';
    }
}
