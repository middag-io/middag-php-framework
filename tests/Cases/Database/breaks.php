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
        ["{$database}/Internal/TransactionGuard.php", 'if ($this->open && !$this->pdo->inTransaction()) {', 'if (false) {'],
    ],
    'a removal with no condition is accepted' => [
        ["{$database}/PdoConnectionAdapter.php", 'if ($conditions === []) {' . "\n" . '            // Empty conditions would compile', 'if (false) {' . "\n" . '            // Empty conditions would compile'],
        ['src/Persistence/Query/QueryBuilder.php', 'if ($this->wheres !== [] && !$this->onlyScopeWheres) {', 'if (true) {'],
    ],
    'the version is recorded before the steps' => [
        ["{$database}/Schema/MigrationRunner.php", '$this->install();' . "\n" . '        $this->upgrade($installed);', '$this->setInstalledVersion($version);' . "\n" . '        $this->install();' . "\n" . '        $this->upgrade($installed);'],
    ],
];
