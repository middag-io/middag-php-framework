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

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Framework code never uses a facade: outside the facade package, the
 * container factory and the defaults registry, no name whose last segment
 * ends in `Facade` appears in code. Comments and `use` imports are ignored.
 *
 * @internal
 */
#[CoversNothing]
final class NoFacadeInFrameworkCodeTest extends TestCase
{
    private const array ALLOWED = [
        'Kernel/Facade/',
        'Kernel/ContainerFactory.php',
        'Kernel/FrameworkDefaults.php',
    ];

    #[Test]
    public function noFrameworkFileUsesAFacade(): void
    {
        $root = \dirname(__DIR__, 2) . '/src/';
        $offenders = [];

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if (!$file->isFile() || 'php' !== $file->getExtension()) {
                continue;
            }

            $relative = substr($file->getPathname(), \strlen($root));

            foreach (self::ALLOWED as $allowed) {
                if (str_starts_with($relative, $allowed)) {
                    continue 2;
                }
            }

            foreach (self::facadeNames((string) file_get_contents($file->getPathname())) as $name) {
                $offenders[] = $relative . ': ' . $name;
            }
        }

        self::assertSame([], $offenders);
    }

    #[Test]
    public function aFacadeCallIsFoundAndAnImportOrACommentIsNot(): void
    {
        $source = <<<'PHP'
            <?php
            namespace App;
            use Middag\Framework\Kernel\Facade\HookFacade;
            /** @see HookFacade */
            final class Service
            {
                // HookFacade::addAction() in a comment
                public function boot(): void
                {
                    HookFacade::addAction('init', static fn () => null);
                }
            }
            PHP;

        self::assertSame(['HookFacade'], self::facadeNames($source));
        self::assertSame([], self::facadeNames("<?php\nuse Middag\\Framework\\Kernel\\Facade\\HookFacade;\n/** @see HookFacade */\nfinal class A {}\n"));
    }

    /**
     * @return list<string>
     */
    private static function facadeNames(string $source): array
    {
        $names = [];
        $inUse = false;
        $depth = 0;

        foreach (token_get_all($source) as $token) {
            if (!\is_array($token)) {
                if ('{' === $token) {
                    ++$depth;
                } elseif ('}' === $token) {
                    --$depth;
                } elseif (';' === $token) {
                    $inUse = false;
                }

                continue;
            }

            // A top-level `use` is an import; inside a class it is a trait use.
            if (T_USE === $token[0] && 0 === $depth) {
                $inUse = true;

                continue;
            }

            if ($inUse || !\in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE], true)) {
                continue;
            }

            $segments = explode('\\', $token[1]);

            if (str_ends_with(end($segments), 'Facade')) {
                $names[] = $token[1];
            }
        }

        return $names;
    }
}
