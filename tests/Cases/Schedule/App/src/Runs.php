<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Schedule\App\src;

use Fiber;
use Middag\Framework\Bus\Contract\UserContextResolverInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Scheduler\Messenger\ScheduledStamp;

/** The work of every schedule: it says that it began, and goes on until the case ends it. */
final class Runs
{
    /** @var list<string> */
    public static array $begun = [];

    /** @var list<string> the times that the runs are of */
    public static array $due = [];

    /** @var list<null|int|string> who asks, in each run */
    public static array $people = [];

    public function __construct(private readonly UserContextResolverInterface $user) {}

    #[AsEventListener]
    public function received(WorkerMessageReceivedEvent $event): void
    {
        $due = $event->getEnvelope()->last(ScheduledStamp::class)?->messageContext->triggeredAt;
        self::$due[] = $due === null ? '' : gmdate('Y-m-d\TH:i\Z', $due->getTimestamp());
    }

    #[AsMessageHandler]
    public function nightly(Nightly $command): void
    {
        $this->run('nightly');
    }

    #[AsMessageHandler]
    public function quarter(Quarter $command): void
    {
        $this->run('quarter');
    }

    #[AsMessageHandler]
    public function local(Local $command): void
    {
        $this->run('local');
    }

    #[AsMessageHandler]
    public function localEarly(LocalEarly $command): void
    {
        $this->run('local_early');
    }

    private function run(string $schedule): void
    {
        self::$begun[] = $schedule;
        self::$people[] = $this->user->getCurrentUserId();
        Fiber::suspend();
    }
}
