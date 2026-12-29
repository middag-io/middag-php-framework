<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

$database = 'src/Database';

return [
    'what failed is committed' => [
        ["{$database}/Internal/DbalTransactionConnectionAdapter.php", '$this->connection->rollBack();', '$this->connection->commit();'],
        ["{$database}/PdoConnectionAdapter.php", '$this->pdo->rollBack();', '$this->pdo->commit();'],
    ],
    'a failure that the code caught is forgotten' => [
        ["{$database}/Internal/TransactionGuard.php", '$this->failure ??= $failure;', ''],
    ],
    'nobody notices that the database ended the transaction' => [
        ["{$database}/Internal/TransactionGuard.php", 'if ($this->open && $this->hasEnded()) {', 'if (false) {'],
    ],
    'a removal with no condition is accepted' => [
        ["{$database}/PdoConnectionAdapter.php", 'if ($conditions === []) {' . "\n" . '            // Empty conditions would compile', 'if (false) {' . "\n" . '            // Empty conditions would compile'],
        ['src/Persistence/Query/QueryBuilder.php', 'if ($this->wheres !== [] && !$this->onlyScopeWheres) {', 'if (true) {'],
    ],
    'the version is recorded before the steps' => [
        'by' => ['m07'],
        ["{$database}/Schema/MigrationRunner.php", '$this->install();' . "\n" . '        $this->upgrade($installed);', '$this->setInstalledVersion($version);' . "\n" . '        $this->install();' . "\n" . '        $this->upgrade($installed);'],
    ],
    'a version that is recorded is applied again' => [
        'by' => ['m01'],
        ["{$database}/Schema/MigrationRunner.php", 'if ($installed >= $version) {', 'if ($installed > $version) {'],
    ],
    'the columns that are missing are not added' => [
        'by' => ['m02'],
        ["{$database}/Schema/MigrationRunner.php", 'if (!$this->adapter->columnExists($table, $column[\'name\'])) {', 'if (false) {'],
    ],
    'the version is not recorded' => [
        'by' => ['m01', 'm02'],
        ["{$database}/Schema/MigrationRunner.php", '$this->upgrade($installed);' . "\n" . '        $this->setInstalledVersion($version);', '$this->upgrade($installed);'],
    ],
    'what waits for the commit runs at once' => [
        'by' => ['d12', 'd13'],
        ["{$database}/AfterCommitQueue.php", '$this->boundaries[$innermost][\'then\'][] = $work;', '$work();'],
        // The second barrier: an e-mail does not leave inside a transaction.
        ["{$database}/AfterCommitQueue.php", 'return $this->depth > 0 || $this->isOpen();', 'return false;'],
    ],
    'a change always says that it found one row' => [
        'by' => ['d08', 'd09'],
        ['src/Persistence/Query/QueryBuilder.php', '            $sql .= $this->compileOrders($dialect) . $dialect->limitOffset($this->limit, null);
        }

        return $connection->execute($sql, $bindings);
    }

    /**
     * Delete all rows matching the current WHERE', '            $sql .= $this->compileOrders($dialect) . $dialect->limitOffset($this->limit, null);
        }

        return max(1, $connection->execute($sql, $bindings));
    }

    /**
     * Delete all rows matching the current WHERE'],
    ],
];
