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

use Symfony\Component\Serializer\Attribute\DiscriminatorMap;

/**
 * Polymorphic fixture for `#[DiscriminatorMap]`.
 *
 * @internal
 */
#[DiscriminatorMap(typeProperty: 'type', mapping: ['card' => SerializedCardPayment::class])]
abstract class SerializedPayment {}
