<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Access;

use Middag\Framework\Tests\Cases\CaseTestCase;
use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;
use Middag\Framework\Tests\Cases\TemporaryProject;

/** @internal */
final class AccessCasesTest extends CaseTestCase
{
    private TemporaryProject $project;

    private ?AccessAdapter $adapter = null;

    protected function setUp(): void
    {
        $this->project = TemporaryProject::from(__DIR__ . '/App');
    }

    protected function tearDown(): void
    {
        $this->adapter?->stop();
        $this->project->remove();
    }

    protected static function set(): string
    {
        return 'access';
    }

    protected static function paths(): array
    {
        return [AccessAdapter::NEW_BROWSER, AccessAdapter::OLD_BROWSER];
    }

    protected static function known(): array
    {
        return [
            'a10' => new Known(Outcome::NotHere, 'Nobody runs the steps with an external address: the framework reads no key of another system, so it is the application that takes one there. That a key opens no address of a session is checked.', notRun: [1, 2, 4]),
            'a18' => new Known(Outcome::NotHere, 'Nobody runs it: the framework creates no key and reads none, in a header or in the address. The application does.', notRun: [1, 2, 3]),
        ];
    }

    protected function adapter(array $suite, array $case, string $path): AccessAdapter
    {
        return $this->adapter = new AccessAdapter($suite, $this->project, $path);
    }
}
