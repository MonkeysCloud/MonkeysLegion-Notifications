<?php

declare(strict_types=1);

namespace MonkeysLegion\Notifications\Sms;

use MonkeysLegion\Notifications\Exceptions\CouldNotSendNotification;
use MonkeysLegion\Notifications\Messages\SmsMessage;

interface SmsTransportInterface
{
    /**
     * @param string $to International number with a plus sign, for example +14155550123.
     *
     * @throws CouldNotSendNotification
     */
    public function send(string $to, SmsMessage $message): void;
}
