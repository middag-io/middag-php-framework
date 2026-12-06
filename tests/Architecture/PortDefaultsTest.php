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

use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\Security\CsrfTokenVerifierInterface;
use Middag\Framework\Kernel\Contract\BootstrapInterface;
use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Every class C port has a default, and every other port has one or is on the
 * closed list of ports that the composition or the host binds. The source is
 * the port matrix of API-STABILITY.md, which `PortMatrixTest` keeps complete.
 *
 * @internal
 */
#[CoversNothing]
final class PortDefaultsTest extends TestCase
{
    /**
     * The class A ports bound by the composition or the host. Class B, B1 and
     * E ports (`HostSessionStorage` and `ServiceLoaderInterface` among them)
     * need a host by nature.
     */
    private const array CLOSED_LIST = [
        AuthenticatorInterface::class,
        CapabilityCheckerInterface::class,
        CsrfTokenVerifierInterface::class,
        BootstrapInterface::class,
        HostComponentContextInterface::class,
    ];

    #[Test]
    public function everyClassCPortHasADefault(): void
    {
        $missing = [];

        foreach ($this->matrix() as $type => [$class, $default]) {
            if ('C' === $class && $this->isNone($default)) {
                $missing[] = $type;
            }
        }

        self::assertSame([], $missing);
    }

    #[Test]
    public function everyClassAPortHasADefaultOrIsOnTheClosedList(): void
    {
        $missing = [];

        foreach ($this->matrix() as $type => [$class, $default]) {
            if ('A' === $class && $this->isNone($default) && !\in_array($type, self::CLOSED_LIST, true)) {
                $missing[] = $type;
            }
        }

        self::assertSame([], $missing);
    }

    #[Test]
    public function theClosedListHoldsOnlyClassAPorts(): void
    {
        $matrix = $this->matrix();

        foreach (self::CLOSED_LIST as $type) {
            self::assertSame('A', $matrix[$type][0] ?? null, $type);
        }
    }

    #[Test]
    public function everyNamedFrameworkDefaultExists(): void
    {
        $missing = [];

        foreach ($this->matrix() as $type => [$class, $default]) {
            if (!\in_array($class, ['A', 'C'], true)) {
                continue;
            }

            preg_match_all('/`([A-Z]\w*(?:\\\\\w+)+)`/', $default, $names);

            foreach ($names[1] as $name) {
                if (!class_exists('Middag\Framework\\' . $name) && !interface_exists('Middag\Framework\\' . $name)) {
                    $missing[] = $type . ' → ' . $name;
                }
            }
        }

        self::assertSame([], $missing);
    }

    private function isNone(string $default): bool
    {
        return '' === $default || str_starts_with($default, 'none');
    }

    /**
     * @return array<string, array{string, string}> type => [class, standalone default]
     */
    private function matrix(): array
    {
        $document = (string) file_get_contents(\dirname(__DIR__, 2) . '/API-STABILITY.md');
        $start = strpos($document, "\n## Ports\n");
        self::assertNotFalse($start);
        $end = strpos($document, "\n## ", $start + 1);
        $section = substr($document, $start, false === $end ? null : $end - $start);

        preg_match_all('/^\| `([^`]+)` \| (A|B1|B|C|D|E|-) \|[^|]*\|(.*)\|\s*$/m', $section, $rows, PREG_SET_ORDER);
        self::assertNotSame([], $rows, 'no row found under "## Ports": the parse is broken');

        $matrix = [];

        foreach ($rows as $row) {
            $matrix[$row[1]] = [$row[2], trim($row[3])];
        }

        return $matrix;
    }
}
