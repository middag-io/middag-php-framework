<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Customer;

use Middag\Framework\Persistence\Model;
use Middag\Framework\Tests\Cases\CaseTestCase;
use Middag\Framework\Tests\Cases\TemporaryProject;

/** @internal */
final class CustomerCasesTest extends CaseTestCase
{
    private ?TemporaryProject $project = null;

    protected function tearDown(): void
    {
        Model::resetSlot();
        $this->project?->remove();
    }

    protected static function set(): string
    {
        return 'customer';
    }

    protected static function known(): array
    {
        return [];
    }

    protected function adapter(array $suite, array $case, string $path): CustomerAdapter
    {
        $this->project = TemporaryProject::from(__DIR__ . '/App');

        return new CustomerAdapter($suite, $this->project->directory);
    }
}
