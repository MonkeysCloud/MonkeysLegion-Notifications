<?php

declare(strict_types=1);

namespace MonkeysLegion\Notifications\Channels;

use MonkeysLegion\Notifications\Contracts\NotifiableInterface;
use MonkeysLegion\Notifications\Contracts\NotificationInterface;
use MonkeysLegion\Notifications\Events\PushTokenExpired;
use MonkeysLegion\Notifications\Exceptions\CouldNotSendNotification;
use MonkeysLegion\Notifications\Exceptions\DeviceTokenExpired;
use MonkeysLegion\Notifications\Messages\PushMessage;
use MonkeysLegion\Notifications\Push\DeviceToken;
use MonkeysLegion\Notifications\Push\PushTransportInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Sends push messages to all devices of a person.
 *
 * routeNotificationFor('push') gives one token or a list of them, each a
 * DeviceToken or a string for the default service.
 * toPush() of the notification gives a PushMessage. Without it, the channel uses
 * "title" and "message" from toArray().
 */
final class PushChannel implements ChannelInterface
{
    /** @var array<string, PushTransportInterface> */
    private array $transports = [];

    /**
     * @param array<string, callable(): PushTransportInterface> $services By name: "fcm", "apns".
     */
    public function __construct(
        private readonly array $services,
        private readonly string $default = 'fcm',
        private readonly ?EventDispatcherInterface $events = null,
    ) {}

    public function send(NotifiableInterface $notifiable, NotificationInterface $notification): void
    {
        $tokens = $this->tokens($notifiable->routeNotificationFor('push'));
        if ($tokens === []) {
            return; // No device.
        }

        $message = $this->message($notifiable, $notification);
        $errors = [];
        foreach ($tokens as $token) {
            // One bad device must not stop the others.
            try {
                $this->transport($token->service)->send($token->token, $message);
            } catch (DeviceTokenExpired) {
                $this->events?->dispatch(new PushTokenExpired($notifiable, $token));
            } catch (\Exception $e) {
                $errors[] = $e;
            }
        }

        if ($errors !== []) {
            throw new CouldNotSendNotification(
                sprintf('Push failed for %d of %d devices: %s', count($errors), count($tokens), $errors[0]->getMessage()),
                0,
                $errors[0],
            );
        }
    }

    /** @return list<DeviceToken> */
    private function tokens(mixed $route): array
    {
        $tokens = [];
        foreach (is_iterable($route) ? $route : [$route] as $token) {
            if (is_string($token) && $token !== '') {
                $token = new DeviceToken($token, $this->default);
            }
            if ($token instanceof DeviceToken) {
                $tokens[$token->service . ':' . $token->token] = $token;
            }
        }

        return array_values($tokens);
    }

    private function message(NotifiableInterface $notifiable, NotificationInterface $notification): PushMessage
    {
        if (is_callable([$notification, 'toPush'])) {
            $message = $notification->toPush($notifiable);
        } else {
            $data = $notification->toArray($notifiable);
            $title = $data['title'] ?? '';
            $body = $data['message'] ?? '';
            $message = new PushMessage(is_string($title) ? $title : '', is_string($body) ? $body : '');
        }

        if (!$message instanceof PushMessage
            || ($message->title === '' && $message->body === '' && $message->data === [] && $message->badge === null)
        ) {
            throw new CouldNotSendNotification($notification::class . ' has no push message. Add a toPush() method.');
        }

        return $message;
    }

    private function transport(string $service): PushTransportInterface
    {
        if (!isset($this->transports[$service])) {
            $create = $this->services[$service] ?? throw new CouldNotSendNotification(
                "The push service \"{$service}\" is not configured."
            );
            $this->transports[$service] = $create();
        }

        return $this->transports[$service];
    }
}
