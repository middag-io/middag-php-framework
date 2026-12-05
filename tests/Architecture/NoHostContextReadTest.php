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

use Middag\Framework\Kernel\HostContext;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Identity reaches the libraries only through `HostComponentContextInterface`,
 * injected by the consumer. {@see HostContext} is a slot a standalone runtime may
 * fill; no class in `src/` reads it.
 *
 * @internal
 */
#[CoversNothing]
final class NoHostContextReadTest extends TestCase
{
    #[Test]
    public function noClassInSrcCallsAMethodOfTheHostContextSlot(): void
    {
        $readers = [];
        $root = dirname(__DIR__, 2) . '/src';
        $own = $root . '/Kernel/HostContext.php';

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)) as $file) {
            if ('php' !== $file->getExtension() || $file->getPathname() === $own) {
                continue;
            }

            if ([] !== $this->staticCallsOnHostContext((string) file_get_contents($file->getPathname()))) {
                $readers[] = substr($file->getPathname(), \strlen($root) + 1);
            }
        }

        self::assertSame([], $readers, 'these files read the HostContext slot');
    }

    #[Test]
    public function theScanSeesAReadOfTheSlotWhateverTheNotation(): void
    {
        $short = '<?php use Middag\Framework\Kernel\HostContext; $c = HostContext::get();';
        $qualified = '<?php $c = ' . HostContext::class . '::get();';
        $write = '<?php ' . HostContext::class . '::set($c);';
        $clean = '<?php use Middag\Framework\Kernel\HostContext; /** @see HostContext::get() */ $c = $injected->componentName();';

        self::assertSame(['get'], $this->staticCallsOnHostContext($short));
        self::assertSame(['get'], $this->staticCallsOnHostContext($qualified));
        self::assertSame(['set'], $this->staticCallsOnHostContext($write));
        self::assertSame([], $this->staticCallsOnHostContext($clean), 'a docblock and an import are not a read');
    }

    /**
     * The names of the static methods that the code calls on a class named
     * `HostContext`, in any notation. Comments and imports do not count.
     *
     * @return list<string>
     */
    private function staticCallsOnHostContext(string $code): array
    {
        $tokens = array_values(array_filter(
            token_get_all($code),
            static fn (mixed $token): bool => !\is_array($token) || !\in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
        ));
        $calls = [];

        foreach ($tokens as $index => $token) {
            if (!\is_array($token) || T_STRING !== $token[0] && T_NAME_QUALIFIED !== $token[0] && T_NAME_FULLY_QUALIFIED !== $token[0]) {
                continue;
            }

            $name = $token[1];
            if ('HostContext' !== $name && !str_ends_with($name, '\HostContext')) {
                continue;
            }

            $next = $tokens[$index + 1] ?? null;
            $method = $tokens[$index + 2] ?? null;

            if (\is_array($next) && T_DOUBLE_COLON === $next[0] && \is_array($method) && T_STRING === $method[0]) {
                $calls[] = $method[1];
            }
        }

        return $calls;
    }
}
