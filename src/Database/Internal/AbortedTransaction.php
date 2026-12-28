<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Database\Internal;

use Doctrine\DBAL\Driver\Exception as DriverFailure;
use Middag\Framework\Exception\MiddagException;

/**
 * A commit that would have committed nothing, as a failure of the driver.
 *
 * @internal
 */
final class AbortedTransaction extends MiddagException implements DriverFailure
{
    public function getSQLState(): string
    {
        // in_failed_sql_transaction
        return '25P02';
    }
}
