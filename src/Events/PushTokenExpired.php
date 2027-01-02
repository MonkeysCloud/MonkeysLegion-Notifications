<?php

declare(strict_types=1);

namespace MonkeysLegion\Notifications\Events;

use MonkeysLegion\Notifications\Contracts\NotifiableInterface;
use MonkeysLegion\Notifications\Push\DeviceToken;

/** Listen to this event to delete the token from your database. */
final readonly class PushTokenExpired
{
    public function __construct(
        public NotifiableInterface $notifiable,
        public DeviceToken $token,
    ) {}
}
