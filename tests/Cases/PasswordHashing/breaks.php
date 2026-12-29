<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

use Symfony\Component\PasswordHasher\Hasher\PlaintextPasswordHasher;

$hasher = 'vendor/symfony/password-hasher/Hasher/NativePasswordHasher.php';

return [
    // The hasher is of Symfony, and the library chooses it.
    'another hasher is bound, which keeps the text' => [
        ['src/Kernel/FrameworkDefaults.php', '$container->register(NativePasswordHasher::class, NativePasswordHasher::class);', '$container->register(NativePasswordHasher::class, \\' . PlaintextPasswordHasher::class . '::class);'],
    ],
    'a row with the smallest cost is not old' => [
        'by' => ['w12'],
        ['src/Kernel/FrameworkDefaults.php', '$container->register(NativePasswordHasher::class, NativePasswordHasher::class);', '$container->register(NativePasswordHasher::class, NativePasswordHasher::class)->setArguments([null, null, 4]);'],
    ],
    'what bcrypt cuts is not hashed before' => [
        [$hasher, 'if (\PASSWORD_BCRYPT === $this->algorithm && (72 < \strlen($plainPassword)', 'if (false && (72 < \strlen($plainPassword)'],
        [$hasher, "if (str_starts_with(\$hashedPassword, '\$2') && (72 <", 'if (false && (72 <'],
    ],
];
