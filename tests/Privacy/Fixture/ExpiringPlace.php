<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Privacy\Fixture;

use Middag\Framework\Privacy\Contract\PersonalDataPlaceInterface;
use Middag\Framework\Privacy\PlaceErasure;

/**
 * A place in memory whose items are gone by themselves in 7 days, so an erasure
 * leaves them.
 *
 * @internal
 */
final class ExpiringPlace implements PersonalDataPlaceInterface
{
    /** @var array<int|string, list<string>> person => texts */
    public array $texts = [];

    public static function name(): string
    {
        return 'deliveries';
    }

    public function export(int|string $person): iterable
    {
        foreach ($this->texts[$person] ?? [] as $text) {
            yield ['text' => $text];
        }
    }

    public function erase(int|string $person): PlaceErasure
    {
        return PlaceErasure::nothing()->withExpiring(7, count($this->texts[$person] ?? []));
    }
}
