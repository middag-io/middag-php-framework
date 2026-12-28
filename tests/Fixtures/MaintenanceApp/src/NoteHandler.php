<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\MaintenanceApp\src;

use Closure;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/** @internal */
#[AsMessageHandler]
final class NoteHandler
{
    /** @var list<int> */
    public static array $handled = [];

    public static ?Closure $while = null;

    public function __invoke(Note $note): void
    {
        self::$handled[] = $note->number;
        self::$while?->__invoke();
    }
}
