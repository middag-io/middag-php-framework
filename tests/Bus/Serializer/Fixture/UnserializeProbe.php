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
 * An object that records in {@see SerializerProbe} when PHP's unserialize()
 * rebuilds it, so a test sees a real unserialize() of a queue row.
 *
 * @internal
 */
final class UnserializeProbe
{
    public string $value = 'probe';

    /**
     * @return array{value: string}
     */
    public function __serialize(): array
    {
        return ['value' => $this->value];
    }

    /**
     * @param array{value: string} $data
     */
    public function __unserialize(array $data): void
    {
        SerializerProbe::$events[] = 'unserialize:' . self::class;
        $this->value = $data['value'];
    }
}
