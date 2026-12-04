<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Resolver;

use Closure;
use Middag\Framework\Exception\MiddagValidationException;
use Middag\Framework\Tests\Http\Fixture\ValidatedTicketDto;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Throwable;

/**
 * A DTO argument marked `#[MapRequestPayload]` is built from the request body
 * and validated by the kernel's value resolver; an argument without the
 * attribute is not read from the body.
 *
 * @internal
 */
#[CoversNothing]
final class ValidatedDtoResolverTest extends TestCase
{
    private ValidatedDtoController $controller;

    #[Test]
    public function supportsAnnotatedClassParameter(): void
    {
        $response = $this->post(['subject' => 'x', 'priority' => 'low', 'customer_id' => '1'], 'store');

        self::assertSame('x', $response->getContent());
    }

    #[Test]
    public function doesNotSupportUnannotatedParameter(): void
    {
        $response = $this->post(['plain' => 'from the body'], 'unannotated');

        self::assertSame('[default]', $response->getContent());
    }

    #[Test]
    public function resolveReturnsHydratedValidatedDto(): void
    {
        $response = $this->post([
            'subject' => 'Network down',
            'priority' => 'urgent',
            'customer_id' => '3',
        ], 'store');

        $controller = $this->controller;

        self::assertInstanceOf(ValidatedTicketDto::class, $controller->ticket);
        self::assertSame('Network down', $controller->ticket->subject);
        self::assertSame(3, $controller->ticket->customerId);
        self::assertSame(200, $response->getStatusCode());
    }

    #[Test]
    public function resolveThrowsOnInvalidPayload(): void
    {
        $thrown = null;

        $harness = KernelHarness::create()
            ->controller(ValidatedDtoController::class)
            ->route('store', '/api/tickets', [ValidatedDtoController::class, 'store'], ['POST'])
            ->build(static function ($container) use (&$thrown): void {
                $container->register('test.capture', ValidatedDtoCapture::class)
                    ->setArguments([static function (Throwable $throwable) use (&$thrown): void {
                        $thrown = $throwable;
                    }])
                    ->addTag('kernel.event_listener', ['event' => 'kernel.exception', 'method' => 'capture', 'priority' => 0]);
            });

        $response = $harness->handleRequest(Request::create('/api/tickets', 'POST', ['priority' => 'nope']));

        self::assertSame(422, $response->getStatusCode());
        self::assertInstanceOf(MiddagValidationException::class, $thrown);
    }

    /**
     * @param array<string, string> $parameters
     */
    private function post(array $parameters, string $action): Response
    {
        $this->controller = new ValidatedDtoController();

        return KernelHarness::create()
            ->controller(ValidatedDtoController::class, $this->controller)
            ->route($action, '/api/tickets', [ValidatedDtoController::class, $action], ['POST'])
            ->handleRequest(Request::create('/api/tickets', 'POST', $parameters));
    }
}

/**
 * @internal
 */
final readonly class ValidatedDtoCapture
{
    /**
     * @param Closure(Throwable): void $sink
     */
    public function __construct(private Closure $sink) {}

    public function capture(ExceptionEvent $event): void
    {
        ($this->sink)($event->getThrowable());
    }
}

/**
 * @internal
 */
final class ValidatedDtoController
{
    public ?ValidatedTicketDto $ticket = null;

    public function store(#[MapRequestPayload] ValidatedTicketDto $ticket): Response
    {
        $this->ticket = $ticket;

        return new Response($ticket->subject);
    }

    public function unannotated(string $plain = '[default]'): Response
    {
        return new Response($plain);
    }

    public function annotatedBuiltin(#[MapRequestPayload] int $annotatedBuiltin = 0): Response
    {
        return new Response((string) $annotatedBuiltin);
    }
}
