<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Fixture;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\Serializer\Attribute\Context;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Uid\Uuid;

/**
 * Entity fixture passed as an Inertia prop: a secret behind `#[Ignore]`, a
 * renamed property, dates, a Uuid and a backed enum.
 *
 * @internal
 */
final class SerializedAccount
{
    #[Ignore]
    public string $passwordHash = 'secret-hash';

    #[Context([DateTimeNormalizer::FORMAT_KEY => 'Y-m-d'])]
    public DateTimeImmutable $birthday;

    #[SerializedName('display_name')]
    public string $displayName = 'Ada';

    public function __construct(
        public Uuid $id,
        public DateTimeImmutable $createdAt,
        public DateTimeZone $timezone,
        public DateInterval $trial,
        public SerializedAccountStatus $status,
    ) {
        $this->birthday = new DateTimeImmutable('1990-05-17T10:00:00+00:00');
    }
}
