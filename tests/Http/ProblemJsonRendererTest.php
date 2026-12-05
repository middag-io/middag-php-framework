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

use LogicException;
use Middag\Framework\Exception\MiddagAuthorizationException;
use Middag\Framework\Exception\MiddagNotFoundException;
use Middag\Framework\Exception\MiddagValidationException;
use Middag\Framework\Http\EventListener\ExceptionRenderListener;
use Middag\Framework\Tests\Http\EventListener\Support\KernelBuilder;
use Middag\Framework\Translation\MessageWithDefault;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Throwable;

/**
 * The same exception renders as the JSON envelope without an `Accept` for
 * problem details and as RFC 9457 `application/problem+json` with it. The
 * problem `type` is `urn:middag:error:<code>`; a 422 lists `violations` as
 * `{propertyPath, title}` entries, the shape of Symfony's
 * `ConstraintViolationListNormalizer`; nothing about the exception class, file
 * or trace is in a 5xx body without debug.
 *
 * @internal
 */
#[CoversClass(ExceptionRenderListener::class)]
final class ProblemJsonRendererTest extends TestCase
{
    private const string PROBLEM = 'application/problem+json';

    #[Test]
    public function theSameExceptionGivesTheEnvelopeAndThenTheProblem(): void
    {
        $failure = new MiddagNotFoundException('Course 7 not found');

        $envelope = $this->handle($failure, ['HTTP_ACCEPT' => 'application/json']);
        $problem = $this->handle($failure, ['HTTP_ACCEPT' => self::PROBLEM]);

        self::assertSame(404, $envelope->getStatusCode());
        self::assertSame(['success' => false, 'error' => 'not_found', 'message' => 'Course 7 not found'], $this->decode($envelope));
        self::assertStringStartsWith('application/json', (string) $envelope->headers->get('Content-Type'));

        self::assertSame(404, $problem->getStatusCode());
        self::assertSame(self::PROBLEM, $problem->headers->get('Content-Type'));
        self::assertSame([
            'type' => 'urn:middag:error:not_found',
            'title' => 'Not Found',
            'status' => 404,
            'detail' => 'Course 7 not found',
            'code' => 'not_found',
        ], $this->decode($problem));
    }

    #[Test]
    public function aValidationFailureListsViolationsAndTheEnvelopeKeepsErrors(): void
    {
        $failure = new MiddagValidationException('Validation failed', [
            'email' => ['Invalid email', new MessageWithDefault('field.required', 'forms', [], 'Required')],
            'name' => 'Too short',
        ]);

        $problem = $this->decode($this->handle($failure, ['HTTP_ACCEPT' => self::PROBLEM]));
        $envelope = $this->decode($this->handle($failure, ['HTTP_ACCEPT' => 'application/json']));

        self::assertSame('urn:middag:error:validation_failed', $problem['type']);
        self::assertSame(422, $problem['status']);
        self::assertSame([
            ['propertyPath' => 'email', 'title' => 'Invalid email'],
            ['propertyPath' => 'email', 'title' => 'Required'],
            ['propertyPath' => 'name', 'title' => 'Too short'],
        ], $problem['violations']);
        self::assertArrayNotHasKey('errors', $problem);

        self::assertSame('validation_failed', $envelope['error']);
        self::assertArrayHasKey('errors', $envelope);
        self::assertArrayNotHasKey('violations', $envelope);
    }

    #[Test]
    public function aSymfonyViolationListBecomesViolations(): void
    {
        $violations = new ConstraintViolationList([
            new ConstraintViolation('This value should not be blank.', null, [], null, 'title', ''),
        ]);
        $failure = new HttpException(422, 'Unprocessable', new ValidationFailedException(null, $violations));

        $problem = $this->decode($this->handle($failure, ['HTTP_ACCEPT' => self::PROBLEM]));

        self::assertSame([['propertyPath' => 'title', 'title' => 'This value should not be blank.']], $problem['violations']);
    }

    #[Test]
    public function theFallbackKeepsSymfonysRawPropertyPath(): void
    {
        $violations = new ConstraintViolationList([
            new ConstraintViolation('This value should not be blank.', null, [], null, 'streetName', ''),
            new ConstraintViolation('This value should be positive.', null, [], null, 'items[0].unitPrice', -1),
            new ConstraintViolation('The form is not valid.', null, [], null, '', null),
        ]);
        $failure = new HttpException(422, 'Unprocessable', new ValidationFailedException(null, $violations));

        $problem = $this->decode($this->handle($failure, ['HTTP_ACCEPT' => self::PROBLEM]));

        self::assertSame(
            ['streetName', 'items[0].unitPrice', ''],
            array_column($problem['violations'], 'propertyPath'),
            'FW-010: the shape of ConstraintViolationListNormalizer, the raw path',
        );
    }

    #[Test]
    public function aWrappedViolationListNeverLeaksThePostedValueIntoTheProblem(): void
    {
        $violations = new ConstraintViolationList([
            new ConstraintViolation(
                'The value "hunter2" is not valid.',
                'The value {{ value }} is not valid.',
                ['{{ value }}' => '"hunter2"'],
                null,
                'config',
                'hunter2',
            ),
        ]);
        // A chain the listener does not convert: the validation failure is not
        // the direct previous of the HTTP exception.
        $failure = new HttpException(422, 'Invalid input', new LogicException('wrap', 0, new ValidationFailedException(null, $violations)));

        $response = $this->handle($failure, ['HTTP_ACCEPT' => self::PROBLEM]);

        self::assertSame(422, $response->getStatusCode());
        self::assertStringNotContainsString('hunter2', (string) $response->getContent());
        self::assertCount(1, $this->decode($response)['violations']);
    }

    #[Test]
    public function aServerErrorLeaksNothingWithoutDebug(): void
    {
        $response = $this->handle(new RuntimeException('SQLSTATE[HY000] password=hunter2'), ['HTTP_ACCEPT' => self::PROBLEM]);
        $body = (string) $response->getContent();

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('urn:middag:error:server_error', $this->decode($response)['type']);
        self::assertSame('Server Error', $this->decode($response)['detail']);
        self::assertStringNotContainsString('hunter2', $body);
        self::assertStringNotContainsString(RuntimeException::class, $body);
        self::assertStringNotContainsString('.php', $body);
        self::assertArrayNotHasKey('violations', $this->decode($response));
    }

    #[Test]
    public function aTypedClientErrorKeepsItsMessageAndItsHeaders(): void
    {
        $response = $this->handle(new MiddagAuthorizationException('Not yours'), ['HTTP_ACCEPT' => self::PROBLEM]);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('Not yours', $this->decode($response)['detail']);
        self::assertSame('urn:middag:error:forbidden', $this->decode($response)['type']);
    }

    #[Test]
    public function anInertiaVisitNeverGetsJson(): void
    {
        $response = $this->handle(new MiddagNotFoundException('gone'), ['HTTP_ACCEPT' => self::PROBLEM, 'HTTP_X_INERTIA' => 'true']);

        self::assertNotSame(self::PROBLEM, $response->headers->get('Content-Type'));
        self::assertStringStartsWith('text/html', (string) $response->headers->get('Content-Type'));
    }

    /**
     * @param array<string, string> $server
     */
    private function handle(Throwable $failure, array $server): Response
    {
        $kernel = (new KernelBuilder())
            ->route('fail', '/fail', static function () use ($failure): never {
                throw $failure;
            })
            ->withErrorPipeline()
            ->build();

        return $kernel->handle(Request::create('/fail', 'GET', server: $server), HttpKernelInterface::MAIN_REQUEST, true);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        $decoded = json_decode((string) $response->getContent(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
