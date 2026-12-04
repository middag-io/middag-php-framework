<?php
declare(strict_types=1);
namespace Middag\Framework\Tests\Http;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Route;
final class ZzReviewProbeTest extends TestCase
{
    public static function boom(string $a): never { throw new \RuntimeException('boom password=hunter2'); }
    public function act(): never { self::boom('argument-value-SENTINEL'); }
    #[Test]
    public function probe(): void
    {
        $logger = new class extends AbstractLogger { public array $records = []; public function log($level, \Stringable|string $message, array $context = []): void { $this->records[] = [$level, (string) $message, $context]; } };
        $r = KernelHarness::create()->logger($logger)->withRoute('x', new Route('/x', ['_controller' => [self::class, 'act']]))->handleRequest(Request::create('/x', server: ['HTTP_ACCEPT' => 'application/json']));
        $resp404 = KernelHarness::create()->withRoute('n', new Route('/n'))->handleRequest(Request::create('/n', server: ['HTTP_ACCEPT' => 'application/json']));
        fwrite(STDERR, "status=".$r->getStatusCode()." records=".count($logger->records)."\n");
        foreach ($logger->records as [$l, $m, $c]) {
            fwrite(STDERR, "level=$l msg=$m\n");
            $e = $c['exception'] ?? null;
            fwrite(STDERR, 'traceAsString contains sentinel: '.var_export($e instanceof \Throwable && str_contains($e->getTraceAsString(), 'SENTINEL'), true)."\n");
        }
        fwrite(STDERR, "404 body: ".$resp404->getContent()."\n");
        self::assertTrue(true);
    }
}
