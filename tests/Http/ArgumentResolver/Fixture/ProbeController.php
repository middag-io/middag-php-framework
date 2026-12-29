<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\ArgumentResolver\Fixture;

use DateTimeImmutable;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Attribute\MapDateTime;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Attribute\MapUploadedFile;
use Symfony\Component\Validator\Constraints\File;

/**
 * A tagged controller whose actions record the arguments they received.
 */
#[AsController]
final class ProbeController
{
    /** @var list<mixed> */
    public array $received = [];

    public function service(Greeter $greeter, int $id): Response
    {
        $this->received = [$greeter, $id];

        return new Response($greeter->greet());
    }

    public function route(int $id): Response
    {
        $this->received = [$id];

        return new Response('ok');
    }

    public function flag(bool $on): Response
    {
        $this->received = [$on];

        return new Response('ok');
    }

    public function slug(string $slug): Response
    {
        $this->received = [$slug];

        return new Response('ok');
    }

    public function optional(?int $id): Response
    {
        $this->received = [$id];

        return new Response('ok');
    }

    public function request(Request $request): Response
    {
        $this->received = [$request];

        return new Response('ok');
    }

    public function payload(#[MapRequestPayload] PayloadDto $dto): Response
    {
        $this->received = [$dto];

        return new Response('ok');
    }

    public function payloadJsonOnly(#[MapRequestPayload(acceptFormat: 'json')] PayloadDto $dto): Response
    {
        $this->received = [$dto];

        return new Response('ok');
    }

    public function payloadStrict(#[MapRequestPayload(serializationContext: ['allow_extra_attributes' => false])] StrictDto $dto): Response
    {
        $this->received = [$dto];

        return new Response('ok');
    }

    public function payloadStatus(#[MapRequestPayload(validationFailedStatusCode: 400)] PayloadDto $dto): Response
    {
        $this->received = [$dto];

        return new Response('ok');
    }

    public function serializedName(#[MapRequestPayload] SerializedNameDto $dto): Response
    {
        $this->received = [$dto];

        return new Response('ok');
    }

    public function date(#[MapRequestPayload] DateDto $dto): Response
    {
        $this->received = [$dto];

        return new Response('ok');
    }

    /**
     * @param list<PayloadDto> $items
     */
    public function payloadList(#[MapRequestPayload(type: PayloadDto::class)] array $items): Response
    {
        $this->received = [$items];

        return new Response('ok');
    }

    public function query(#[MapQueryString] QueryDto $query): Response
    {
        $this->received = [$query];

        return new Response('ok');
    }

    public function queryStatus(#[MapQueryString(validationFailedStatusCode: 422)] QueryDto $query): Response
    {
        $this->received = [$query];

        return new Response('ok');
    }

    public function upload(#[MapUploadedFile] UploadedFile $avatar): Response
    {
        $this->received = [$avatar];

        return new Response('ok');
    }

    public function uploadNamed(#[MapUploadedFile(name: 'photo')] UploadedFile $picture): Response
    {
        $this->received = [$picture];

        return new Response('ok');
    }

    /**
     * @param list<UploadedFile> $documents
     */
    public function uploadList(#[MapUploadedFile] array $documents): Response
    {
        $this->received = [$documents];

        return new Response('ok');
    }

    public function uploadLimited(#[MapUploadedFile(constraints: new File(maxSize: '1k'))] UploadedFile $avatar): Response
    {
        $this->received = [$avatar];

        return new Response('ok');
    }

    public function uploadOptional(#[MapUploadedFile] ?UploadedFile $avatar = null): Response
    {
        $this->received = [$avatar];

        return new Response('ok');
    }

    public function formDate(#[MapRequestPayload] FormDateDto $dto): Response
    {
        $this->received = [$dto];

        return new Response('ok');
    }

    public function isoDate(#[MapRequestPayload] IsoDateDto $dto): Response
    {
        $this->received = [$dto];

        return new Response('ok');
    }

    public function fieldDate(#[MapRequestPayload] FieldDateDto $dto): Response
    {
        $this->received = [$dto];

        return new Response('ok');
    }

    public function fieldDateQuery(#[MapQueryString(validationFailedStatusCode: 422)] FieldDateDto $dto): Response
    {
        $this->received = [$dto];

        return new Response('ok');
    }

    public function inheritedFieldDate(#[MapRequestPayload] InheritedFieldDateDto $dto): Response
    {
        $this->received = [$dto];

        return new Response('ok');
    }

    public function isoDateQuery(#[MapQueryString(validationFailedStatusCode: 422)] IsoDateDto $dto): Response
    {
        $this->received = [$dto];

        return new Response('ok');
    }

    public function routeDate(DateTimeImmutable $at): Response
    {
        $this->received = [$at];

        return new Response('ok');
    }

    public function routeDateAttribute(#[MapDateTime] DateTimeImmutable $at): Response
    {
        $this->received = [$at];

        return new Response('ok');
    }

    public function optionalRouteDate(?DateTimeImmutable $at): Response
    {
        $this->received = [$at];

        return new Response('ok');
    }

    public function routeDateFormat(#[MapDateTime(format: 'Y-m-d H:i')] DateTimeImmutable $at): Response
    {
        $this->received = [$at];

        return new Response('ok');
    }

    public function optionalFields(#[MapRequestPayload] OptionalFieldsDto $dto): Response
    {
        $this->received = [$dto];

        return new Response('ok');
    }

    public function formRequest(TitleFormRequest $form): Response
    {
        $this->received = [$form];

        return new Response('ok');
    }
}
