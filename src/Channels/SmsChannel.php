<?php

declare(strict_types=1);

namespace MonkeysLegion\Notifications\Channels;

use MonkeysLegion\Notifications\Contracts\NotifiableInterface;
use MonkeysLegion\Notifications\Contracts\NotificationInterface;
use MonkeysLegion\Notifications\Exceptions\CouldNotSendNotification;
use MonkeysLegion\Notifications\Messages\SmsMessage;
use MonkeysLegion\Notifications\Sms\SmsTransportInterface;

/**
 * Sends text messages.
 *
 * routeNotificationFor('sms') gives the phone number, with the country code.
 * toSms() of the notification gives an SmsMessage or a string. Without it, the
 * channel uses "message" from toArray().
 */
final readonly class SmsChannel implements ChannelInterface
{
    public function __construct(private SmsTransportInterface $transport) {}

    public function send(NotifiableInterface $notifiable, NotificationInterface $notification): void
    {
        $route = $notifiable->routeNotificationFor('sms');
        if (!is_string($route) || trim($route) === '') {
            return; // No phone number.
        }

        $number = preg_replace('/[\s().\-]+/', '', $route);
        if (!is_string($number) || preg_match('/^\+[1-9]\d{6,14}$/D', $number) !== 1) {
            throw new CouldNotSendNotification(
                'The phone number must be international, with a plus sign and the country code.'
            );
        }

        $message = is_callable([$notification, 'toSms'])
            ? $notification->toSms($notifiable)
            : $notification->toArray($notifiable)['message'] ?? null;
        if (is_string($message)) {
            $message = new SmsMessage($message);
        }

        // Every message costs money, so never send an empty or a made-up one.
        if (!$message instanceof SmsMessage || trim($message->text) === '') {
            throw new CouldNotSendNotification($notification::class . ' has no text for SMS. Add a toSms() method.');
        }

        $this->transport->send($number, $message);
    }
}
