<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus;

use InvalidArgumentException;
use Middag\Framework\Bus\Attribute\Delivery;
use Middag\Framework\Bus\Enum\OnLost;
use ReflectionClass;

/**
 * What a type of message says about its delivery, with every part filled.
 *
 * The order is: what the application says for the type, then the
 * {@see Delivery} attribute of its class, then the default. Each part is read
 * by itself, so an application may say only the total time of a type whose
 * attribute says only to hold.
 *
 * The default is to repeat, with a total time of three days. A type that says
 * nothing about a lost delivery is repeated, and `$onLostDeclared` is false so
 * that whoever runs the work can say so once in the log.
 *
 * @api
 */
final readonly class DeliveryPolicy
{
    /**
     * The total time of a type that declares none: three days.
     */
    public const int DEFAULT_DEADLINE_SECONDS = 259200;

    /**
     * @param OnLost $onLost          to repeat or to hold
     * @param int    $deadlineSeconds the total time of the work, in seconds
     * @param bool   $onLostDeclared  false when neither the application nor the type said what to do with a lost delivery
     */
    public function __construct(
        public OnLost $onLost = OnLost::Repeat,
        public int $deadlineSeconds = self::DEFAULT_DEADLINE_SECONDS,
        public bool $onLostDeclared = false,
    ) {
        if ($deadlineSeconds < 1) {
            throw new InvalidArgumentException('The total time of a delivery is at least 1 second.');
        }
    }

    /**
     * The policy of a message, or of its class.
     *
     * @param class-string|object           $message  the message, or its class
     * @param array<class-string, Delivery> $declared what the application says, by class; a class answers for its subclasses and an interface for who implements it, and the exact class comes first
     */
    public static function of(object|string $message, array $declared = []): self
    {
        $class = is_object($message) ? $message::class : $message;

        $fromApplication = self::declaredFor($class, $declared);
        $fromType = self::attributeOf($class);

        $onLost = $fromApplication->onLost ?? $fromType->onLost ?? null;
        $deadline = $fromApplication->deadlineSeconds ?? $fromType->deadlineSeconds ?? null;

        return new self(
            $onLost ?? OnLost::Repeat,
            $deadline ?? self::DEFAULT_DEADLINE_SECONDS,
            $onLost instanceof OnLost,
        );
    }

    /**
     * Whether the total time is over at `$now`, for work first dispatched at
     * `$firstDispatchedAt` (both in seconds of the Unix epoch).
     */
    public function isPastDeadline(int $firstDispatchedAt, int $now): bool
    {
        return $now - $firstDispatchedAt >= $this->deadlineSeconds;
    }

    /**
     * @param class-string                  $class
     * @param array<class-string, Delivery> $declared
     */
    private static function declaredFor(string $class, array $declared): ?Delivery
    {
        if (isset($declared[$class])) {
            return $declared[$class];
        }

        foreach ($declared as $type => $delivery) {
            if (is_a($class, $type, true)) {
                return $delivery;
            }
        }

        return null;
    }

    /**
     * The attribute of the class, or of the nearest parent that has one.
     *
     * @param class-string $class
     */
    private static function attributeOf(string $class): ?Delivery
    {
        if (!class_exists($class) && !interface_exists($class)) {
            return null;
        }

        for ($reflection = new ReflectionClass($class); false !== $reflection; $reflection = $reflection->getParentClass()) {
            $attributes = $reflection->getAttributes(Delivery::class);

            if ([] !== $attributes) {
                return $attributes[0]->newInstance();
            }
        }

        return null;
    }
}
