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

use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\Framework\Kernel\ContainerFactory;
use Middag\Framework\Kernel\Contract\BootstrapInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use stdClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * Services are private by default: `setPublic(true)` appears in `src/` only
 * in the host visibility pass and in the synthetic definitions of the
 * container factory, which Symfony requires public ("A synthetic service
 * must be public"). The synthetics are the `Psr\Container\ContainerInterface`
 * placeholder and the ids the host passes to `ContainerFactory::build()`.
 * The one other call is the `test.service_container` locator of
 * `TestServiceContainerPass`, which exists in the test environment only.
 *
 * The scan reads PHP tokens, so a mention in a comment does not count.
 *
 * @internal
 */
#[CoversClass(HostVisibilityPass::class)]
#[CoversClass(ContainerFactory::class)]
final class SetPublicOnlyInHostVisibilityPassTest extends TestCase
{
    /**
     * The allowed call sites: file relative to `src/` => [enclosing method => count].
     */
    private const array ALLOWED = [
        'Kernel/Container/HostVisibilityPass.php' => ['publish' => 2],
        // The test-services locator, registered in the test environment only.
        'Kernel/Container/TestServiceContainerPass.php' => ['process' => 1],
        'Kernel/ContainerFactory.php' => ['registerSyntheticDefinitions' => 2],
        // Carries the visibility the swapped definition already had.
        'Kernel/Facade/FacadeSwapPass.php' => ['process' => 1],
    ];

    /** The synthetic ids the factory always registers, besides the host's. */
    private const array FRAMEWORK_SYNTHETICS = [ContainerInterface::class];

    #[Test]
    public function setPublicTrueAppearsOnlyInTheHostPassAndTheSynthetics(): void
    {
        $found = [];
        $root = dirname(__DIR__, 2) . '/src/';

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $relative = substr($file->getPathname(), strlen($root));

            foreach ($this->setPublicTrueCalls((string) file_get_contents($file->getPathname())) as $method) {
                $found[$relative][$method] = ($found[$relative][$method] ?? 0) + 1;
            }
        }

        ksort($found);
        $allowed = self::ALLOWED;
        ksort($allowed);

        self::assertSame($allowed, $found, 'setPublic(true) outside the host visibility pass and the synthetic definitions');
    }

    #[Test]
    public function theScanSeesACallSplitOverLinesAndIgnoresComments(): void
    {
        $code = "<?php\n// ->setPublic(true)\n/** setPublic(true) */\nfunction f(\$d) {\n    \$d\n        ->setPublic(\n            true\n        );\n    \$d->setPublic(false);\n}\n";

        self::assertSame(['f'], $this->setPublicTrueCalls($code));
    }

    #[Test]
    public function theSyntheticsAreTheContainerPlaceholderAndTheHostIds(): void
    {
        $container = (new ContainerFactory())->build($this->bootstrap(), ['host.global' => stdClass::class]);

        foreach ([...self::FRAMEWORK_SYNTHETICS, 'host.global'] as $id) {
            self::assertInstanceOf(ContainerBuilder::class, $container);
            self::assertTrue($container->getDefinition($id)->isSynthetic(), $id);
            self::assertTrue($container->getDefinition($id)->isPublic(), $id);
        }

        $synthetics = array_keys(array_filter(
            $container->getDefinitions(),
            static fn (Definition $definition): bool => $definition->isSynthetic(),
        ));
        sort($synthetics);
        $expected = [...self::FRAMEWORK_SYNTHETICS, 'host.global', 'service_container'];
        sort($expected);

        self::assertSame($expected, $synthetics, 'no other synthetic definition is registered by the framework');
    }

    #[Test]
    public function theScanSeesEveryFormThatCanMakeAnIdPublic(): void
    {
        $code = "<?php\nfunction a(\$d) { \$d->setPublic(\\true); }\nfunction b(\$d) { \$d->setPublic(1 === 1); }\nfunction c(\$d, \$v) { \$d->setPublic(\$v); }\nfunction d() { return new Alias('x', true); }\nfunction e() { return new \\Symfony\\Component\\DependencyInjection\\Alias('x', \\true); }\nfunction f(\$d) { \$d->setPublic(false); \$d->setPublic(\\false); return [new Alias('x'), new Alias('x', false)]; }\n";

        self::assertSame(['a', 'b', 'c', 'd', 'e'], $this->setPublicTrueCalls($code));
    }

    /**
     * Every call that can make an id public: `setPublic()` with any argument
     * other than `false`, and `new Alias()` with a second argument other than
     * `false`.
     *
     * @return list<string> the enclosing function of each such call
     */
    private function setPublicTrueCalls(string $code): array
    {
        $tokens = array_values(array_filter(
            token_get_all($code),
            static fn (array|string $token): bool => !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
        ));
        $calls = [];
        $function = '';

        foreach ($tokens as $i => $token) {
            if (is_array($token) && $token[0] === T_FUNCTION && is_array($tokens[$i + 1] ?? null) && $tokens[$i + 1][0] === T_STRING) {
                $function = $tokens[$i + 1][1];
            }

            if (!is_array($token) || ($tokens[$i + 1] ?? null) !== '(') {
                continue;
            }

            $name = ltrim($token[1], '\\');
            $position = strrpos($name, '\\');
            $short = $position === false ? $name : substr($name, $position + 1);

            if ($token[0] === T_STRING && strcasecmp($short, 'setPublic') === 0) {
                $public = $this->arguments($tokens, $i + 1)[0] ?? '';
            } elseif (in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
                && strcasecmp($short, 'Alias') === 0
                && is_array($tokens[$i - 1] ?? null) && $tokens[$i - 1][0] === T_NEW) {
                $public = $this->arguments($tokens, $i + 1)[1] ?? 'false';
            } else {
                continue;
            }

            if (strcasecmp(ltrim($public, '\\'), 'false') !== 0) {
                $calls[] = $function;
            }
        }

        return $calls;
    }

    /**
     * The top-level arguments of the call whose `(` is at $open, each as its
     * tokens' text joined.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     *
     * @return list<string>
     */
    private function arguments(array $tokens, int $open): array
    {
        $arguments = [''];
        $depth = 0;

        for ($k = $open, $count = count($tokens); $k < $count; ++$k) {
            $text = is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];

            if (in_array($text, ['(', '[', '{'], true)) {
                if (++$depth === 1) {
                    continue;
                }
            } elseif (in_array($text, [')', ']', '}'], true)) {
                if (--$depth === 0) {
                    break;
                }
            } elseif ($text === ',' && $depth === 1) {
                $arguments[] = '';

                continue;
            }

            $arguments[count($arguments) - 1] .= $text;
        }

        return array_values(array_filter($arguments, static fn (string $argument): bool => $argument !== ''));
    }

    private function bootstrap(): BootstrapInterface
    {
        return new class implements BootstrapInterface {
            public function configure(ContainerBuilder $builder): void {}

            public function platform(): string
            {
                return 'standalone';
            }

            public function getProjectRoot(): string
            {
                return '';
            }

            /** @return array<string, mixed> */
            public function getOptions(): array
            {
                return [];
            }
        };
    }
}
