<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Runtime\Internal;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;

/**
 * Writes the line `version_started` when the application runs another version
 * than the last one that ran, so who reads the log sees what changed. The copies
 * that share the pool write it once.
 *
 * @internal
 */
final class VersionMarkListener implements EventSubscriberInterface
{
    private const string KEY = 'version.started';

    private bool $checked = false;

    public function __construct(
        private readonly CacheItemPoolInterface $pool,
        private readonly LoggerInterface $logger,
        private readonly string $version,
    ) {}

    public function onRequest(RequestEvent $event): void
    {
        if ($event->isMainRequest()) {
            $this->mark();
        }
    }

    public function mark(): void
    {
        if ($this->checked) {
            return;
        }

        $this->checked = true;
        $item = $this->pool->getItem(self::KEY);

        if ($item->isHit() && $item->get() === $this->version) {
            return;
        }

        // A mark that cannot be kept would come back at each request.
        if ($this->pool->save($item->set($this->version))) {
            // A warning, so the log of production has it.
            $this->logger->warning('version_started');
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // After the request has its id.
            KernelEvents::REQUEST => ['onRequest', 1000],
            WorkerStartedEvent::class => 'mark',
        ];
    }
}
