<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Database\Support;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\PDO\Connection;
use PDO;
use PDOException;

/**
 * A database that does the commit, and whose connection falls before it answers. As
 * with MySQL, PDO goes on saying that the transaction is open.
 *
 * @internal
 */
final class CommitWithNoAnswer implements Middleware
{
    public function wrap(Driver $driver): Driver
    {
        return new class($driver) extends AbstractDriverMiddleware {
            public function connect(array $params): Connection
            {
                return new Connection(new class('sqlite::memory:') extends PDO {
                    public function getAttribute(int $attribute): mixed
                    {
                        return $attribute === PDO::ATTR_DRIVER_NAME ? 'mysql' : parent::getAttribute($attribute);
                    }

                    public function commit(): bool
                    {
                        parent::commit();
                        $this->beginTransaction();

                        $lost = new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
                        $lost->errorInfo = ['HY000', 2006, 'MySQL server has gone away'];

                        throw $lost;
                    }
                });
            }
        };
    }
}
