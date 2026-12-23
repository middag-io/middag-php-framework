<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Serializer\Fixture;

use LogicException;
use RuntimeException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Always fails, with a marker in the message, in the previous exception and
 * in an argument of the trace.
 *
 * @internal
 */
#[AsMessageHandler]
final class SecretiveHandler
{
    public const string MARKER = 'MARKER-7f3a';

    public function __invoke(RetryCommand $command): never
    {
        $this->call(self::MARKER . '-argument');
    }

    private function call(string $credential): never
    {
        throw new RuntimeException(
            'the provider refused password=' . self::MARKER . '-outer for client 42',
            7,
            new LogicException('GET https://user:' . self::MARKER . '-inner@api.example.org/v1 answered ' . strlen($credential)),
        );
    }
}
