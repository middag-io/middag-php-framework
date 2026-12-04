<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Conformance;

use RuntimeException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * Handler of {@see ConformanceCommand}: records the value, then ends the way
 * the command says. The record is static because a host registers the class
 * in its own container and the kit has no other way to read it.
 *
 * @api
 */
#[AsMessageHandler]
final class ConformanceCommandHandler
{
    /** @var list<string> values in the order they were handled */
    public static array $handled = [];

    public function __invoke(ConformanceCommand $command): void
    {
        self::$handled[] = $command->value;

        match ($command->behavior) {
            ConformanceCommand::UNRECOVERABLE => throw new UnrecoverableMessageHandlingException('conformance: unrecoverable'),
            ConformanceCommand::RECOVERABLE => throw new RecoverableMessageHandlingException('conformance: recoverable'),
            ConformanceCommand::FAIL => throw new RuntimeException('conformance: fail'),
            default => null,
        };
    }

    public static function reset(): void
    {
        self::$handled = [];
    }
}
