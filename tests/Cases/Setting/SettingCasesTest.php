<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Setting;

use Middag\Framework\Tests\Cases\CaseSet;
use Middag\Framework\Tests\Cases\CaseTestCase;
use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;
use PHPUnit\Framework\Attributes\Test;

/** @internal */
final class SettingCasesTest extends CaseTestCase
{
    private ?SettingAdapter $adapter = null;

    protected function tearDown(): void
    {
        $this->adapter?->clear();
    }

    /** What the cases of a screen ask, with the sources that exist with no host. */
    #[Test]
    public function theSameHoldsWithTheSourcesThatExistWithNoHost(): void
    {
        $adapter = $this->adapter(CaseSet::named('setting')->suite, [], '');

        $adapter->load(['sources' => [['environment', ['retries' => '5']], ['file', ['retries' => 9]]]]);
        self::assertSame(['value' => 5, 'origin' => 'environment', 'overridden' => ['file']], $adapter->value(['name' => 'retries']));

        $adapter->load(['sources' => [['environment', ['note' => 'many']], ['file', ['note' => 'one']]]]);
        self::assertSame(['value' => 'many', 'origin' => 'environment', 'overridden' => ['file']], $adapter->value(['name' => 'note']));

        $adapter->load(['sources' => [['environment', ['retries' => '0', 'sandbox' => '0']], ['file', ['retries' => 4, 'sandbox' => true]]]]);
        self::assertSame(['value' => 0, 'origin' => 'environment', 'overridden' => ['file']], $adapter->value(['name' => 'retries']));
        self::assertSame(['value' => false, 'origin' => 'environment', 'overridden' => ['file']], $adapter->value(['name' => 'sandbox']));

        $adapter->load(['sources' => [['environment', ['label' => '']], ['file', []]]]);
        self::assertSame(['value' => 'Send', 'origin' => 'default', 'overridden' => []], $adapter->value(['name' => 'label']));
    }

    protected static function set(): string
    {
        return 'setting';
    }

    protected static function known(): array
    {
        return [
            's12' => new Known(Outcome::Missing, 'An empty text is the value where the reader takes one, and the origin is right. Nobody answers `ok`: the library has no declaration of the settings, so nothing says that what was loaded is good.', [1 => ['ok'], 3 => ['ok']]),
            's13' => new Known(Outcome::Missing, 'Nobody runs it. The library reads a text, and has no declaration of what is required. An empty text gives the default that the caller says.', notRun: [1]),
            's14' => new Known(Outcome::NotHere, 'Nobody runs it. With no host there is no screen where somebody saves a setting.', notRun: [1, 2]),
            's15' => new Known(Outcome::NotHere, 'Nobody runs it. With no host there is no screen where somebody saves a setting. From the environment, zero and no are values: see the test above.', notRun: [1, 2, 3]),
            's32' => new Known(Outcome::NotHere, 'Nobody runs it. With no host there is no screen where somebody saves a setting. From the environment, a blank goes back to the default: see the test above.', notRun: [1, 2]),
        ];
    }

    protected function adapter(array $suite, array $case, string $path): SettingAdapter
    {
        return $this->adapter = new SettingAdapter($suite);
    }
}
