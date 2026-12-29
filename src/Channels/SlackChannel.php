<?php
declare(strict_types=1);

namespace MonkeysLegion\Notifications\Channels;

use MonkeysLegion\Notifications\Contracts\NotifiableInterface;
use MonkeysLegion\Notifications\Contracts\NotificationInterface;
use MonkeysLegion\Notifications\Messages\SlackMessage;

/**
 * MonKeysLegion Framework — Notifications Package
 *
 * Slack notification channel — sends messages via Slack incoming webhooks.
 *
 * The notifiable should implement routeNotificationFor('slack') to return
 * the Slack webhook URL.
 *
 * @copyright 2026 MonKeysCloud Team
 * @license   MIT
 */
final class SlackChannel implements ChannelInterface
{
    public function send(NotifiableInterface $notifiable, NotificationInterface $notification): void
    {
        $webhookUrl = $notifiable->routeNotificationFor('slack');

        if (!is_string($webhookUrl) || $webhookUrl === '') {
            return; // No Slack webhook configured
        }

        $message = is_callable([$notification, 'toSlack']) ? $notification->toSlack($notifiable) : null;

        if (!$message instanceof SlackMessage) {
            // Fall back to simple text
            $text = $notification->toArray($notifiable)['message'] ?? null;
            $message = (new SlackMessage())->text(is_string($text) ? $text : 'Notification');
        }

        $this->dispatch($webhookUrl, $message->toJson());
    }

    /**
     * Send the payload to the Slack webhook URL.
     */
    private function dispatch(string $webhookUrl, string $payload): void
    {
        $ch = curl_init($webhookUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);

        if ($response === false) {
            throw new \RuntimeException("Slack webhook failed: {$error}");
        }

        if ($httpCode !== 200) {
            throw new \RuntimeException("Slack webhook returned HTTP {$httpCode}: {$response}");
        }
    }
}
