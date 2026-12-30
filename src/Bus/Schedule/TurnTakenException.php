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

use Middag\Framework\Exception\MiddagException;

/**
 * A recurring command was not repeated, because of its turn.
 *
 * @internal
 */
final class TurnTakenException extends MiddagException {}
