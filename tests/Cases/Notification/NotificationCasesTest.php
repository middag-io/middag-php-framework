<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Notification;

use Middag\Framework\Tests\Cases\CaseTestCase;
use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;
use Middag\Framework\Tests\Cases\TemporaryProject;

/** @internal */
final class NotificationCasesTest extends CaseTestCase
{
    private ?TemporaryProject $project = null;

    protected function tearDown(): void
    {
        $this->project?->remove();
    }

    protected static function set(): string
    {
        return 'notification';
    }

    protected static function known(): array
    {
        return [
            'n54' => new Known(Outcome::Missing, 'Nothing takes a safe destination: out of production, the mail goes to the server that is configured, and to the person.', [3 => ['to']]),
            'n55' => new Known(Outcome::Missing, 'As n54: with a server configured, the message goes to the person.', [3 => ['sent', 'to', 'dropped']]),
            'n56' => new Known(Outcome::Missing, 'Out of production, steps 4 to 6 are as n55: the message goes to the person. Nobody runs steps 1 to 3, which are of a host that says no environment: with no host, the application does not start without one.', [6 => ['sent', 'to']], notRun: [1, 2, 3]),
        ];
    }

    protected function adapter(array $suite, array $case, string $path): NotificationAdapter
    {
        $this->project = TemporaryProject::from(__DIR__ . '/App');

        return new NotificationAdapter($suite, $this->project->directory);
    }
}
