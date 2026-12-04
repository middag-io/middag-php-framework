<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Fixture;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Middag\Framework\Http\Inertia\InertiaResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Uid\Uuid;

/**
 * Controller fixture for the serializer wiring through the kernel: a
 * `#[MapRequestPayload]` action and an Inertia page with object props.
 *
 * @internal
 */
final class SerializerParityController
{
    public function store(#[MapRequestPayload] SerializedTicketDto $ticket): JsonResponse
    {
        return new JsonResponse([
            'subject' => $ticket->subject,
            'role' => $ticket->role,
            'due_at' => $ticket->dueAt?->format('Y-m-d'),
            'reference' => $ticket->reference?->toRfc4122(),
            'tags' => $ticket->tags,
            'payment' => $ticket->payment instanceof SerializedCardPayment ? $ticket->payment->last4 : null,
        ]);
    }

    public function show(Request $request): Response
    {
        $root = new SerializedNode('root');
        $root->child = new SerializedNode('child');
        $root->child->child = new SerializedNode('grandchild');

        return (new InertiaResponse('Account/Show', [
            'account' => new SerializedAccount(
                Uuid::fromString('0192f0a4-7c1e-7d3a-9b1e-2f3c4d5e6f70'),
                new DateTimeImmutable('2026-01-02T03:04:05+00:00'),
                new DateTimeZone('America/Sao_Paulo'),
                new DateInterval('P14D'),
                SerializedAccountStatus::Active,
            ),
            'tree' => $root,
        ], $request))->toResponse();
    }
}
