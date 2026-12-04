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

use Middag\Framework\Persistence\Contract\EntityInterface;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Tests\Persistence\Fixture\Note;
use Middag\Framework\Tests\Persistence\Fixture\Writer;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * No entity or domain class extends `Model` (FW-013): the Model is
 * infrastructure for fast writes, and domain code reaches storage through
 * repositories that hydrate plain entities. An entity is a class that
 * implements `EntityInterface`; a domain class is one declared under an
 * `Entity` or `Domain` namespace segment.
 *
 * @internal
 */
#[CoversNothing]
final class NoEntityExtendsModelTest extends TestCase
{
    #[Test]
    public function noEntityExtendsModel(): void
    {
        $offenders = [];
        foreach ($this->declaredClasses() as $class) {
            if (is_subclass_of($class, EntityInterface::class) && is_subclass_of($class, Model::class)) {
                $offenders[] = $class;
            }
        }

        self::assertSame([], $offenders, 'These entities extend Model: ' . implode(', ', $offenders));
    }

    #[Test]
    public function noClassUnderAnEntityOrDomainNamespaceExtendsModel(): void
    {
        $offenders = [];
        foreach ($this->declaredClasses() as $class) {
            $segments = explode('\\', $class);
            array_pop($segments);

            if (array_intersect($segments, ['Entity', 'Domain']) !== [] && is_subclass_of($class, Model::class)) {
                $offenders[] = $class;
            }
        }

        self::assertSame([], $offenders, 'These domain classes extend Model: ' . implode(', ', $offenders));
    }

    #[Test]
    public function modelAndEntityInterfaceAreUnrelated(): void
    {
        self::assertFalse(is_subclass_of(Model::class, EntityInterface::class), 'Model is not an entity');
        self::assertFalse(is_a(EntityInterface::class, Model::class, true));
    }

    #[Test]
    public function theScanSeesTheEntityFixtureAndTheModelFixtures(): void
    {
        $classes = $this->declaredClasses();

        self::assertContains(Note::class, $classes, 'an entity the scan must see');
        self::assertContains(Writer::class, $classes, 'a Model the scan must see');
        self::assertContains(Model::class, $classes);
    }

    /**
     * Every class declared under `src/` and `tests/`, found by namespace and
     * class declaration, autoloaded on demand.
     *
     * @return list<class-string>
     */
    private function declaredClasses(): array
    {
        $classes = [];
        foreach ([dirname(__DIR__, 2) . '/src', dirname(__DIR__, 2) . '/tests'] as $root) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));

            /** @var SplFileInfo $file */
            foreach ($files as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }

                $source = (string) file_get_contents($file->getPathname());
                if (preg_match('/^namespace\s+([^;]+);/m', $source, $namespace) !== 1) {
                    continue;
                }

                if (preg_match_all('/^(?:final\s+|abstract\s+|readonly\s+)*class\s+(\w+)/m', $source, $names) < 1) {
                    continue;
                }

                foreach ($names[1] as $name) {
                    $class = $namespace[1] . '\\' . $name;

                    if (class_exists($class)) {
                        $classes[] = $class;
                    }
                }
            }
        }

        return $classes;
    }
}
