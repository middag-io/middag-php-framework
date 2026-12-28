<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Schedule;

use Symfony\Component\Messenger\Stamp\NonSendableStampInterface;

/**
 * Which `#[RecurringCommand]` a message of a schedule came from
 * ({@see RecurringCommandDeclaration::id()}). It stays in the process.
 *
 * @internal
 */
final readonly class DeclarationStamp implements NonSendableStampInterface
{
    public function __construct(public string $id) {}
}
