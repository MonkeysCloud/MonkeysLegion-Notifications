<?php

declare(strict_types=1);

namespace MonkeysLegion\Notifications\Push;

use MonkeysLegion\Notifications\Exceptions\CouldNotSendNotification;
use MonkeysLegion\Notifications\Exceptions\DeviceTokenExpired;
use MonkeysLegion\Notifications\Messages\PushMessage;

interface PushTransportInterface
{
    /**
     * @throws DeviceTokenExpired       When the app is gone from the device.
     * @throws CouldNotSendNotification
     */
    public function send(string $token, PushMessage $message): void;
}
