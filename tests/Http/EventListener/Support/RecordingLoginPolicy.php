<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\EventListener\Support;

use Middag\Framework\Http\Security\Contract\HostLoginPolicyInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * A login policy with a fixed answer that records what it was asked.
 *
 * @internal
 */
final class RecordingLoginPolicy implements HostLoginPolicyInterface
{
    public int $asked = 0;

    /** @var list<string> */
    public array $remembered = [];

    /** @var list<string> the local targets the listener passed */
    public array $targets = [];

    public function __construct(
        private readonly bool $required,
    ) {}

    public function loginRequired(Request $request): bool
    {
        ++$this->asked;

        return $this->required;
    }

    public function rememberTarget(Request $request, string $localTarget): void
    {
        $this->remembered[] = $request->getRequestUri();
        $this->targets[] = $localTarget;
    }
}
