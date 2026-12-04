<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http;

use Middag\Framework\Form\AbstractForm;
use Middag\Framework\Form\FormValidator;
use Middag\Framework\Tests\Http\Fixture\TicketForm;
use Middag\Framework\Tests\Http\Fixture\TicketFormController;
use Middag\Framework\Tests\Http\Support\Host\HostKernel;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * A form submitted through the kernel: undeclared keys never reach
 * validated(), and choice fields only accept their options.
 *
 * @internal
 */
#[CoversClass(AbstractForm::class)]
#[CoversClass(FormValidator::class)]
final class FormSubmissionKernelTest extends TestCase
{
    #[Test]
    public function validatedReturnsOnlyTheDeclaredFields(): void
    {
        $result = $this->submit([
            'title' => 'Printer down',
            'status' => 'open',
            'tags' => ['bug'],
            'intro' => 'posted to a display field',
            'is_admin' => '1',
        ]);

        self::assertTrue($result['valid']);
        self::assertSame(['title' => 'Printer down', 'status' => 'open', 'tags' => ['bug']], $result['validated']);
    }

    #[Test]
    public function choiceFieldsRefuseValuesOutsideTheirOptions(): void
    {
        $result = $this->submit([
            'title' => ['not', 'a', 'string'],
            'status' => 'deleted',
            'tags' => ['bug', 'security'],
        ]);

        self::assertFalse($result['valid']);
        self::assertSame(['title', 'status', 'tags'], $result['errors']);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{valid: bool, errors: list<string>, validated: array<string, mixed>}
     */
    private function submit(array $body): array
    {
        $routes = new RouteCollection();
        $routes->add('store', (new Route('/tickets', ['_controller' => [TicketFormController::class, 'store']]))->setMethods(['POST']));

        $kernel = HostKernel::build($routes, [TicketFormController::class], [TicketForm::class]);

        $response = $kernel->handle((new ServerRequest('POST', '/tickets'))->withParsedBody($body));

        self::assertSame(200, $response->getStatusCode());

        return json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }
}
