<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Tooling;

use Middag\Framework\Bus\Schedule\RecurringCommandCatalog;
use Middag\Framework\Http\Security\CsrfTokenVerifierInterface;
use Middag\Framework\Http\Session\HostSessionStorage;
use Middag\Framework\Translation\TranslationProbeInterface;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The port matrix of API-STABILITY.md ("Ports") is complete and honest: every
 * interface under a `Contract` namespace and every Symfony contract that a
 * conformance kit covers has a row with a class, the types of class E and of the
 * one-ended class B are exactly the `@experimental` ones, and every other port
 * the framework owns is `@api`.
 *
 * @internal
 */
#[CoversNothing]
final class PortMatrixTest extends TestCase
{
    private const array CLASSES = ['A', 'B', 'B1', 'C', 'D', 'E', '-'];

    /** Symfony contracts and framework types outside a `Contract` namespace that the ports table names. */
    private const array NAMED_PORTS = [
        TransportInterface::class,
        TranslatorInterface::class,
        AdapterInterface::class,
        HttpClientInterface::class,
        PasswordHasherInterface::class,
        TranslationProbeInterface::class,
        CsrfTokenVerifierInterface::class,
        HostSessionStorage::class,
        RecurringCommandCatalog::class,
    ];

    #[Test]
    public function everyContractInterfaceAndEveryKitCoveredSymfonyContractHasARow(): void
    {
        $matrix = $this->matrix();
        $expected = [...$this->contractInterfaces(), ...self::NAMED_PORTS];

        self::assertNotEmpty($matrix, 'no row found under "## Ports": the parse is broken');
        self::assertSame([], array_values(array_diff($expected, array_keys($matrix))), 'in the code but missing from the matrix');
        self::assertSame([], array_values(array_diff(array_keys($matrix), $expected)), 'in the matrix but not a Contract interface or a named port');
    }

    #[Test]
    public function everyRowNamesAKnownClassAndAnExistingType(): void
    {
        foreach ($this->matrix() as $type => $class) {
            self::assertContains($class, self::CLASSES, $type);
            self::assertTrue(interface_exists($type) || class_exists($type), $type . ' does not exist');
        }
    }

    #[Test]
    public function classEAndTheOneEndedClassBAreTheExperimentalTypesAndNothingElseIs(): void
    {
        $fromMatrix = [];

        foreach ($this->matrix() as $type => $class) {
            if (\in_array($class, ['E', 'B1'], true)) {
                $fromMatrix[] = $type;
            }
        }

        sort($fromMatrix);

        $scan = StabilityScanner::scan(dirname(__DIR__, 2) . '/src');

        self::assertSame($scan['experimental'], $fromMatrix);
    }

    #[Test]
    public function everyOtherPortTheFrameworkOwnsIsApi(): void
    {
        $scan = StabilityScanner::scan(dirname(__DIR__, 2) . '/src');

        foreach ($this->matrix() as $type => $class) {
            if (!str_starts_with($type, 'Middag\Framework\\') || \in_array($class, ['E', 'B1', '-'], true)) {
                continue;
            }

            self::assertContains($type, $scan['api'], $type . ' is class ' . $class . ' and must be tagged @api');
        }
    }

    #[Test]
    public function aTypeAppearsInTheMatrixOnce(): void
    {
        $document = (string) file_get_contents(dirname(__DIR__, 2) . '/API-STABILITY.md');
        preg_match_all('/^\| `([^`]+)` \| (?:A|B1|B|C|D|E|-) \|/m', $this->portsSection($document), $matches);

        self::assertSame(array_values(array_unique($matches[1])), $matches[1]);
    }

    /**
     * @return array<string, string> type => class
     */
    private function matrix(): array
    {
        $document = (string) file_get_contents(dirname(__DIR__, 2) . '/API-STABILITY.md');
        preg_match_all('/^\| `([^`]+)` \| (A|B1|B|C|D|E|-) \|/m', $this->portsSection($document), $matches);

        $matrix = array_combine($matches[1], $matches[2]);
        ksort($matrix);

        return $matrix;
    }

    private function portsSection(string $document): string
    {
        $start = strpos($document, "\n## Ports\n");
        self::assertNotFalse($start, 'API-STABILITY.md has no "## Ports" section');

        $end = strpos($document, "\n## ", $start + 1);

        return substr($document, $start, false === $end ? null : $end - $start);
    }

    /**
     * @return list<string>
     */
    private function contractInterfaces(): array
    {
        $types = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src'));

        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            if ('php' !== $file->getExtension()) {
                continue;
            }

            $code = (string) file_get_contents($file->getPathname());

            if (1 !== preg_match('/^namespace ([^;]+\\\Contract);/m', $code, $namespace)) {
                continue;
            }

            preg_match_all('/^interface (\w+)/m', $code, $interfaces);

            foreach ($interfaces[1] as $name) {
                $types[] = $namespace[1] . '\\' . $name;
            }
        }

        sort($types);

        return $types;
    }
}
