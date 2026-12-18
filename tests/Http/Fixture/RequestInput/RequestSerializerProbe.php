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

/**
 * A host service that takes the request serializer by its public id, as a
 * host adapter's value resolver does.
 *
 * @internal
 */
final readonly class RequestSerializerProbe
{
    public function __construct(
        public object $serializer,
    ) {}
}
