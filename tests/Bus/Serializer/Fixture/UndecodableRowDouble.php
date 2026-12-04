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

use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;

/**
 * Stands in for the 8.1 failure that carries the row as it was read, on a
 * symfony/messenger line (7.4) whose exception has no such argument. Only
 * loaded where the parent has no `encodedEnvelope` property.
 *
 * @internal
 */
final class UndecodableRowDouble extends MessageDecodingFailedException
{
    /**
     * @param array<string, mixed> $encodedEnvelope
     */
    public function __construct(string $message, public array $encodedEnvelope)
    {
        parent::__construct($message);
    }
}
