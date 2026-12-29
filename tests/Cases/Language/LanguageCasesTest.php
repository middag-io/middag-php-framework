<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Language;

use Middag\Framework\Tests\Cases\CaseTestCase;
use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;
use Middag\Framework\Tests\Cases\TemporaryProject;

/** @internal */
final class LanguageCasesTest extends CaseTestCase
{
    private TemporaryProject $project;

    protected function setUp(): void
    {
        $this->project = TemporaryProject::from(__DIR__ . '/App');
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    /** The label of a field takes a key and no value, so it runs only the cases with none. */
    public static function cases(): iterable
    {
        yield from parent::cases();

        foreach (['l01', 'l03'] as $id) {
            yield $id . ' ' . LanguageAdapter::LABEL => [$id, LanguageAdapter::LABEL];
        }
    }

    protected static function paths(): array
    {
        return [LanguageAdapter::SERVICE];
    }

    protected static function set(): string
    {
        return 'language';
    }

    protected static function known(): array
    {
        return [
            'l03 service' => new Known(Outcome::Fails, 'The key shows, and nobody is told. For a label, the log says it once.', [1 => ['told'], 2 => ['told']]),
            'l13' => new Known(Outcome::NotHere, 'Nobody runs it. The library sends the instant and never writes a date. The browser does it, in the zone of the person.', notRun: [1, 2]),
            'l20' => new Known(Outcome::NotHere, 'With no host there is no zone of a host, and the first step reads in UTC, as l21 asks. The two steps with a zone that the application chose are right.', [1 => ['at']]),
        ];
    }

    protected function adapter(array $suite, array $case, string $path): LanguageAdapter
    {
        return new LanguageAdapter($suite, $path, $this->project);
    }
}
