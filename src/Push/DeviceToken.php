<?php

declare(strict_types=1);

namespace MonkeysLegion\Notifications\Push;

/** The address of an app on one device. */
final readonly class DeviceToken
{
    /**
     * @param string $token   What the app got from the service.
     * @param string $service The service that made the token: "fcm" or "apns".
     */
    public function __construct(
        public string $token,
        public string $service,
    ) {}

    public static function fcm(string $token): self
    {
        return new self($token, 'fcm');
    }

    public static function apns(string $token): self
    {
        return new self($token, 'apns');
    }
}
