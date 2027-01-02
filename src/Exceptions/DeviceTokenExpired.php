<?php

declare(strict_types=1);

namespace MonkeysLegion\Notifications\Exceptions;

/** The app is no longer on the device, so its token will never work again. */
final class DeviceTokenExpired extends CouldNotSendNotification {}
