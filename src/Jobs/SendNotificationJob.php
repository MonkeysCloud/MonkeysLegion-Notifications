<?php

declare(strict_types=1);

namespace MonkeysLegion\Notifications\Jobs;

use MonkeysLegion\DI\Traits\ContainerAware;
use MonkeysLegion\Notifications\Contracts\NotifiableInterface;
use MonkeysLegion\Notifications\Contracts\NotificationInterface;
use MonkeysLegion\Notifications\NotificationManager;
use MonkeysLegion\Queue\Contracts\ShouldQueue;
use MonkeysLegion\Queue\Contracts\DispatchableJobInterface;
use Psr\Log\LoggerInterface;

class SendNotificationJob implements ShouldQueue, DispatchableJobInterface
{
    use ContainerAware;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public readonly NotifiableInterface $notifiable,
        public readonly NotificationInterface $notification
    ) {
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        try {
            /** @var NotificationManager $manager */
            $manager = $this->resolve(NotificationManager::class);
            $manager->sendNow($this->notifiable, $this->notification);
        } catch (\Throwable $e) {
            if (!$this->has(LoggerInterface::class)) {
                throw $e;
            }

            /** @var LoggerInterface $logger */
            $logger = $this->resolve(LoggerInterface::class);
            $logger->warning('Failed to dispatch SendNotificationJob', [
                'notifiable' => $this->notifiable,
                'notification' => $this->notification,
                'message' => $e->getMessage(),
            ]);
        }
    }
}
