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

/**
 * A class outside the payload contract that behaves like a gadget: it has a
 * `fromPayload()` and a constructor, and says so when any runs.
 *
 * @internal
 */
final class GadgetMessage
{
    public function __construct()
    {
        SerializerProbe::$events[] = 'gadget:construct';
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        SerializerProbe::$events[] = 'gadget:fromPayload';

        return new self();
    }
}
