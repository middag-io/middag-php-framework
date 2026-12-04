<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Architecture;

use FilesystemIterator;
use Middag\Framework\Database\PdoConnectionAdapter;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

use const T_NAME_FULLY_QUALIFIED;
use const T_NAME_QUALIFIED;
use const T_STRING;

/**
 * FW-013: persistence code reaches the database only through the connection
 * seam (`Database\Contract\ConnectionAdapterInterface`). No file under
 * `src/Persistence/` names PDO, Doctrine DBAL or `illuminate/*` in code
 * (prose in comments is not code and is skipped), and none uses the
 * concrete `Database\PdoConnectionAdapter`.
 *
 * @internal
 */
#[CoversNothing]
final class PersistenceUsesConnectionSeamTest extends TestCase
{
    private const array FORBIDDEN_NAMES = ['PDO', 'PDOStatement', 'PDOException', PdoConnectionAdapter::class];

    private const array FORBIDDEN_NAMESPACES = ['Doctrine\\', 'Illuminate\\'];

    #[Test]
    public function noPersistenceFileNamesPdoDbalIlluminateOrThePdoAdapter(): void
    {
        $offences = [];
        $files = 0;

        foreach ($this->phpFiles(dirname(__DIR__, 2) . '/src/Persistence') as $file) {
            ++$files;
            foreach (token_get_all((string) file_get_contents($file)) as $token) {
                if (!is_array($token) || !in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                    continue;
                }

                $name = ltrim($token[1], '\\');
                $forbidden = in_array($name, self::FORBIDDEN_NAMES, true);

                foreach (self::FORBIDDEN_NAMESPACES as $namespace) {
                    $forbidden = $forbidden || str_starts_with($name, $namespace);
                }

                if ($forbidden) {
                    $offences[] = sprintf('%s:%d uses %s', substr($file, strlen(dirname(__DIR__, 2)) + 1), $token[2], $name);
                }
            }
        }

        self::assertGreaterThan(10, $files, 'The scan found no persistence sources.');
        self::assertSame([], $offences, "Persistence code must use only the connection seam:\n" . implode("\n", $offences));
    }

    /**
     * @return iterable<string>
     */
    private function phpFiles(string $directory): iterable
    {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                yield $file->getPathname();
            }
        }
    }
}
