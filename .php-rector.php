<?php

declare(strict_types=1);

use Rector\CodeQuality\Rector\ClassConstFetch\VariableConstFetchToClassConstFetchRector;
use Rector\CodingStyle\Rector\ArrowFunction\ArrowFunctionDelegatingCallToFirstClassCallableRector;
use Rector\CodingStyle\Rector\FuncCall\FunctionFirstClassCallableRector;
use Rector\CodingStyle\Rector\Stmt\NewlineAfterStatementRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\Assign\RemoveUnusedVariableAssignRector;
use Rector\DeadCode\Rector\Cast\RecastingRemovalRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveEmptyClassMethodRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveNullTagValueNodeRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedConstructorParamRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPrivateMethodParameterRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPrivateMethodRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPublicMethodParameterRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessParamTagRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessReturnTagRector;
use Rector\DeadCode\Rector\Property\RemoveUnusedPrivatePropertyRector;
use Rector\DeadCode\Rector\Property\RemoveUselessVarTagRector;
use Rector\PHPUnit\PHPUnit100\Rector\Class_\ParentTestClassConstructorRector;
use Rector\Php55\Rector\FuncCall\GetCalledClassToStaticClassRector;
use Rector\Php71\Rector\FuncCall\RemoveExtraParametersRector;
use Rector\Php73\Rector\FuncCall\RegexDashEscapeRector;
use Rector\Php81\Rector\Array_\ArrayToFirstClassCallableRector;
use Rector\Set\ValueObject\SetList;

$cacheDir = __DIR__ . '/.cache';
if (!is_dir($cacheDir) && (!mkdir($cacheDir, 0755, true) && !is_dir($cacheDir))) {
    throw new RuntimeException(sprintf('Directory "%s" was not created', $cacheDir));
}

return RectorConfig::configure()
    ->withCache(__DIR__ . '/.cache/rector')
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/tests',
    ])
    ->withRootFiles()
    // Rector 2.5 flipped withImportNames() $removeUnusedImports to default true,
    // and its removal is not {@see}-docblock-aware: it strips imports referenced
    // only from docblock {@see} tags, breaking the generated @api xRef links.
    // Keep it off (the pre-2.5 default) so docblock-only imports survive.
    ->withImportNames(removeUnusedImports: false)
    ->withIndent()
    ->withPhpSets(php83: true)
    ->withSets([
        SetList::CODE_QUALITY,
        SetList::CODING_STYLE,
        SetList::DEAD_CODE,
        // SetList::NAMING is not listed: rector 2.8 ships it as an empty rule set
        // (config/set/naming.php => rules([])), so it registers nothing and every
        // Naming rule this project used to skip is now unregistered or deprecated.
        SetList::PRIVATIZATION,
        SetList::TYPE_DECLARATION,
        // The early-return and instanceof rules are part of CODE_QUALITY since rector 2.9.
    ])
    // Versioned PHPUnit sets (PHPUNIT_120) were removed in rector 2.6 —
    // composer-based detection replaces them and follows the installed
    // phpunit version automatically.
    ->withComposerBased(phpunit: true)
    ->withSkip([
        ArrayToFirstClassCallableRector::class,
        ArrowFunctionDelegatingCallToFirstClassCallableRector::class,
        FunctionFirstClassCallableRector::class,
        GetCalledClassToStaticClassRector::class,
        NewlineAfterStatementRector::class,
        RecastingRemovalRector::class,
        RegexDashEscapeRector::class,
        RemoveEmptyClassMethodRector::class,
        RemoveNullTagValueNodeRector::class,
        RemoveUnusedConstructorParamRector::class,
        RemoveUnusedPrivateMethodParameterRector::class,
        RemoveUnusedPrivateMethodRector::class,
        RemoveUnusedPrivatePropertyRector::class,
        RemoveUnusedPublicMethodParameterRector::class,
        RemoveUnusedVariableAssignRector::class,
        RemoveUselessParamTagRector::class,
        RemoveUselessReturnTagRector::class,
        RemoveUselessVarTagRector::class,
        VariableConstFetchToClassConstFetchRector::class,
        // The wrong hosts of the conformance kits are test cases that PHPUnit
        // builds with a method name, so they must not get a constructor.
        ParentTestClassConstructorRector::class => [__DIR__ . '/tests/Conformance/Violation'],
        // The argument exists from symfony/doctrine-messenger 8.1; Rector reads
        // the installed 7.4, where the method takes none.
        RemoveExtraParametersRector::class => [__DIR__ . '/src/Bus/Transport/ClaimingConnection.php'],
        // The containers the example applications dump at test time.
        __DIR__ . '/tests/Fixtures/*/var/*',
    ]);
