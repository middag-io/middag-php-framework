<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Queue;

use Doctrine\DBAL\Connection as DbalConnection;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use Middag\Framework\Runtime\Internal\StandaloneSecrets;
use Middag\Framework\Tests\Cases\Queue\App\src\CaseClock;
use SensitiveParameter;

/**
 * The time of the case for the transport of Symfony 7.4 and 8.1, which makes its dates
 * by itself, with no clock and no function that a test can replace. Each date
 * that it sends to the database moves from the time of the machine to the one of
 * the case. From 8.2, transport-clock.php is enough.
 */
final class TransportTime implements Middleware
{
    public static function connection(StandaloneSecrets $secrets): DbalConnection
    {
        $connection = $secrets->connection();
        $configuration = $connection->getConfiguration();
        $configuration->setMiddlewares([...$configuration->getMiddlewares(), new self()]);

        return DriverManager::getConnection($connection->getParams(), $configuration);
    }

    /** The date and the move are of the same second only when the second is not at its end. */
    public static function awaitTheStartOfASecond(): void
    {
        $passed = microtime(true) - time();

        if ($passed > 0.7) {
            usleep((int) ((1.01 - $passed) * 1_000_000));
        }
    }

    public function wrap(Driver $driver): Driver
    {
        return new class($driver) extends AbstractDriverMiddleware {
            public function connect(#[SensitiveParameter] array $params): Connection
            {
                return new class(parent::connect($params)) extends AbstractConnectionMiddleware {
                    public function prepare(string $sql): Statement
                    {
                        return new class(parent::prepare($sql)) extends AbstractStatementMiddleware {
                            private string $headers = '';

                            public function bindValue(int|string $param, mixed $value, ParameterType $type): void
                            {
                                if (is_string($value) && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D', $value) === 1) {
                                    $second = (int) strtotime($value . ' UTC');

                                    // What was read from a row comes back in the time of the case already.
                                    if (abs($second - time()) < abs($second - CaseClock::$now)) {
                                        $value = gmdate('Y-m-d H:i:s', $this->ofTheCase($second - time()));
                                    }
                                }

                                if (is_string($value) && str_contains($value, 'X-Message-Stamp-delay')) {
                                    $this->headers = $value;
                                }

                                parent::bindValue($param, $value, $type);
                            }

                            /** A wait ends in the next whole second, and a second of the case is always whole. */
                            private function ofTheCase(int $fromNow): int
                            {
                                if ($fromNow > 0 && preg_match('/X-Message-Stamp-delay.*?delay\W+(\d+)/', $this->headers, $delay) === 1) {
                                    $fromNow = (int) ceil((int) $delay[1] / 1000);
                                }

                                return CaseClock::$now + $fromNow;
                            }
                        };
                    }
                };
            }
        };
    }
}
