<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\ArgumentResolver\Fixture;

use Symfony\Component\Serializer\Attribute\SerializedName;

final class SerializedNameDto
{
    public function __construct(
        #[SerializedName('legacy_title')]
        public string $pageTitle,
    ) {}
}
