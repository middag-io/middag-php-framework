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

use InvalidArgumentException;
use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\Contract\CommandInterface;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * The one message the conformance kits send. How its handler ends is part of
 * the payload, so the choice survives a host queue that stores it as plain
 * primitives through {@see CommandSerializer}.
 *
 * A host that runs {@see HostTaskFailureSemanticsConformanceTestCase} registers
 * {@see ConformanceCommandHandler} on the bus its task boots.
 *
 * @api
 */
final readonly class ConformanceCommand implements CommandInterface
{
    /** The handler succeeds. */
    public const string OK = 'ok';

    /** The handler throws {@see UnrecoverableMessageHandlingException}. */
    public const string UNRECOVERABLE = 'unrecoverable';

    /** The handler throws {@see RecoverableMessageHandlingException}. */
    public const string RECOVERABLE = 'recoverable';

    /** The handler throws a plain exception: the retry strategy decides. */
    public const string FAIL = 'fail';

    private const array BEHAVIORS = [self::OK, self::UNRECOVERABLE, self::RECOVERABLE, self::FAIL];

    public function __construct(
        public string $value,
        public string $behavior = self::OK,
    ) {
        if (!in_array($behavior, self::BEHAVIORS, true)) {
            throw new InvalidArgumentException(sprintf('Unknown conformance behavior "%s".', $behavior));
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return ['value' => $this->value, 'behavior' => $this->behavior];
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        $value = $payload['value'] ?? null;
        $behavior = $payload['behavior'] ?? null;

        if (!is_string($value) || !is_string($behavior)) {
            throw new InvalidArgumentException('A conformance command needs a string value and behavior.');
        }

        return new self($value, $behavior);
    }
}
