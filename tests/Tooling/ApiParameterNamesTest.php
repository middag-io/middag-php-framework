<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      Michael Meneses <michael@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Tooling;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use SplFileInfo;

/**
 * Parameter names of `@api` methods are part of the contract (callers may pass
 * named arguments), so they follow one convention: camelCase, never an
 * underscore. A new `@api` method with a snake_case parameter fails here.
 *
 * @internal
 */
#[CoversNothing]
final class ApiParameterNamesTest extends TestCase
{
    private const string DECLARATION = '~/\*\*((?:(?!\*/).)*?)\*/\s*(?:#\[[^\]]*\]\s*)*(?:(?:final|abstract|readonly)\s+)*(?:class|interface|trait|enum)\s+(\w+)~s';

    #[Test]
    public function noApiMethodTakesAParameterWithAnUnderscore(): void
    {
        $types = $this->apiTypesInSrc();
        self::assertNotEmpty($types, 'no @api type found: the scan is broken');

        $offending = [];

        foreach ($types as $type) {
            $class = new ReflectionClass($type);

            foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC | ReflectionMethod::IS_PROTECTED) as $method) {
                if ($method->getDeclaringClass()->getName() !== $class->getName()) {
                    continue;
                }

                foreach ($method->getParameters() as $parameter) {
                    if (str_contains($parameter->getName(), '_')) {
                        $offending[] = $type . '::' . $method->getName() . '($' . $parameter->getName() . ')';
                    }
                }
            }
        }

        self::assertSame([], $offending, 'parameters of @api methods must be camelCase');
    }

    /**
     * @return list<class-string>
     */
    private function apiTypesInSrc(): array
    {
        $types = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src'));

        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            if ('php' !== $file->getExtension()) {
                continue;
            }

            $code = (string) file_get_contents($file->getPathname());
            if (1 !== preg_match('/^namespace ([^;]+);/m', $code, $namespace)) {
                continue;
            }

            preg_match_all(self::DECLARATION, $code, $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                $type = $namespace[1] . '\\' . $match[2];

                if (1 === preg_match('/@api\b/', $match[1]) && (class_exists($type) || interface_exists($type) || trait_exists($type) || enum_exists($type))) {
                    $types[] = $type;
                }
            }
        }

        sort($types);

        return array_values(array_unique($types));
    }
}
