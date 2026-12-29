<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

$framework = 'src';

return [
    'nobody notices a lost delivery' => [
        ["{$framework}/Bus/Middleware/RejectLostDeliveryMiddleware.php", '?->redelivered === true', '?->redelivered === null'],
    ],
    'the total time has no end' => [
        ["{$framework}/Bus/DeliveryPolicy.php", 'return $now - $firstDispatchedAt >= $this->deadlineSeconds;', 'return false;'],
    ],
    'nobody is warned' => [
        ["{$framework}/Bus/Worker/DeliveryListener.php", "\$this->logger?->warning(\n                'The last delivery", "(static fn (string \$message, array \$context): null => null)(\n                'The last delivery"],
        ["{$framework}/Bus/Worker/DeliveryListener.php", "\$this->logger?->warning(\n            \$event", "(static fn (string \$message, array \$context): null => null)(\n            \$event"],
    ],
    'the text of the error is kept' => [
        ["{$framework}/Bus/Worker/FailureDetailsListener.php", 'sprintf(self::MESSAGE, $reference)', '$throwable->getMessage()'],
    ],
    'any class is built from what arrives' => [
        ["{$framework}/Bus/Command/CommandSerializer.php", 'is_subclass_of($type, CommandInterface::class)', 'class_exists($type)'],
    ],
    'a type is named at each failure' => [
        'by' => ['q46'],
        ["{$framework}/Bus/Worker/DeliveryListener.php", '$this->told[$class] = true;', ''],
    ],
    'a lost delivery is told as a known failure' => [
        'by' => ['q46', 'q49'],
        ["{$framework}/Bus/Worker/DeliveryListener.php", "\$event->getThrowable() instanceof LostDeliveryException\n", "false\n"],
    ],
];
