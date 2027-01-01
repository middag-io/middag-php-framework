<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Signal\App\src;

use Middag\Framework\Observability\RequestId;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class JobHandler
{
    public function __construct(private RequestId $requestId) {}

    public function __invoke(Job $job): void
    {
        Application::$seen['job'] = $this->requestId->current();
    }
}
