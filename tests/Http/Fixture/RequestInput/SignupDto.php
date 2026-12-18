<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Fixture\RequestInput;

use DateTimeImmutable;
use Symfony\Component\Serializer\Attribute\Context;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;

/**
 * A request DTO with a camelCase property, a renamed one, a date and a date
 * with its own `#[Context]` format.
 *
 * @internal
 */
final class SignupDto
{
    public string $fullName = '';

    #[SerializedName('mail')]
    public string $emailAddress = '';

    public int $seatCount = 0;

    public ?DateTimeImmutable $startsOn = null;

    #[Context([DateTimeNormalizer::FORMAT_KEY => 'd/m/Y'])]
    public ?DateTimeImmutable $endsOn = null;
}
