<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Violation;

use DateTimeImmutable;
use Middag\Framework\Privacy\Contract\PersonalDataPlaceInterface;
use Middag\Framework\Privacy\PlaceErasure;
use RuntimeException;

/**
 * A place that never looks at the person, fails when it is empty and has a name
 * that is not a code.
 *
 * @internal
 */
final class ForgetsThePersonPlace implements PersonalDataPlaceInterface
{
    /** @var list<string> */
    private array $texts = [];

    public static function name(): string
    {
        return 'The notes';
    }

    public function add(): string
    {
        return $this->texts[] = bin2hex(random_bytes(6));
    }

    public function export(int|string $person): iterable
    {
        foreach ($this->texts as $text) {
            yield ['text' => $text, 'at' => new DateTimeImmutable('2026-01-01')];
        }
    }

    public function erase(int|string $person): PlaceErasure
    {
        if ($this->texts === []) {
            throw new RuntimeException('There is nothing to erase.');
        }

        $this->texts = [];

        return PlaceErasure::nothing();
    }
}
