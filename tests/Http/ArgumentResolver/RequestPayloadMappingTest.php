<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\ArgumentResolver;

use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\PayloadDto;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Stream;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;

/**
 * A mapped DTO is validated before the action runs, and a failure is the
 * shared validation error (FW-019, FW-003): the 422 body with a field map under
 * the wire names. The action never sees an invalid object.
 *
 * @internal
 */
#[CoversNothing]
final class RequestPayloadMappingTest extends TestCase
{
    #[Test]
    public function anInvalidDtoIsTheSharedErrorAndTheActionNeverRuns(): void
    {
        $ran = false;
        $harness = $this->harness($ran);

        $response = $harness->handle($this->json('{"price":-5,"full_name":""}'));

        self::assertFalse($ran, 'the action runs only for a valid DTO');
        self::assertSame(422, $response->getStatusCode());

        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertFalse($body['success']);
        self::assertSame('validation_failed', $body['error']);
        self::assertIsArray($body['errors']);
        self::assertSame(['price', 'full_name'], array_keys($body['errors']));
    }

    #[Test]
    public function aValidDtoReachesTheAction(): void
    {
        $ran = false;
        $harness = $this->harness($ran);

        $response = $harness->handle($this->json('{"price":5,"full_name":"Ada"}'));

        self::assertTrue($ran);
        self::assertSame(200, $response->getStatusCode());
    }

    private function harness(bool &$ran): KernelHarness
    {
        return KernelHarness::create()->route('store', '/items', static function (#[MapRequestPayload] PayloadDto $dto) use (&$ran): Response {
            $ran = true;

            return new Response($dto->fullName);
        }, ['POST']);
    }

    private function json(string $body): ServerRequest
    {
        return (new ServerRequest('POST', '/items'))
            ->withHeader('Accept', 'application/json')
            ->withHeader('Content-Type', 'application/json')
            ->withBody(Stream::create($body));
    }
}
