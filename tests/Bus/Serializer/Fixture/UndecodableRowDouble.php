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

use AllowDynamicProperties;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;

/**
 * Stands in for the 8.1 failure that carries the row as it was read, on a
 * symfony/messenger line (7.4) whose exception has no such argument. Only
 * constructed where the parent has no `encodedEnvelope` property.
 *
 * @internal
 */
#[AllowDynamicProperties]
final class UndecodableRowDouble extends MessageDecodingFailedException
{
    /**
     * The property is set dynamically instead of declared: on 8.x the parent
     * declares it readonly, and a redeclaration is a fatal error as soon as
     * this file is loaded (a scan of tests/ loads every class).
     *
     * @param array<string, mixed> $encodedEnvelope
     */
    public function __construct(string $message, array $encodedEnvelope)
    {
        parent::__construct($message);
        $this->{'encodedEnvelope'} = $encodedEnvelope;
    }
}
