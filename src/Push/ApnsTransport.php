<?php

declare(strict_types=1);

namespace MonkeysLegion\Notifications\Push;

use MonkeysLegion\Notifications\Exceptions\CouldNotSendNotification;
use MonkeysLegion\Notifications\Exceptions\DeviceTokenExpired;
use MonkeysLegion\Notifications\Http\CurlHttpClient;
use MonkeysLegion\Notifications\Http\HttpClientInterface;
use MonkeysLegion\Notifications\Messages\PushMessage;

/** Apple Push Notification service, with an authentication key (.p8). */
final class ApnsTransport implements PushTransportInterface
{
    /** Apple wants a new token after 20 to 60 minutes. */
    private const int TOKEN_LIFETIME = 3000;

    private readonly Jwt $jwt;
    private ?string $token = null;
    private int $signedAt = 0;

    /**
     * @param string $topic      The bundle ID of the app.
     * @param string $privateKey The .p8 file from the Apple developer account, or its content.
     * @param bool   $sandbox    For apps that Xcode installed.
     */
    public function __construct(
        private readonly string $teamId,
        private readonly string $keyId,
        private readonly string $topic,
        #[\SensitiveParameter]
        string $privateKey,
        private readonly bool $sandbox = false,
        private readonly HttpClientInterface $http = new CurlHttpClient(),
    ) {
        if ($teamId === '' || $keyId === '' || $topic === '') {
            throw new \InvalidArgumentException('APNs needs a team ID, a key ID and the bundle ID of the app.');
        }
        if (!str_contains($privateKey, '-----BEGIN')) {
            $content = is_file($privateKey) ? file_get_contents($privateKey) : false;
            if ($content === false) {
                throw new \InvalidArgumentException('The APNs key file cannot be read.');
            }
            $privateKey = $content;
        }
        $this->jwt = new Jwt($privateKey, 'ES256');
    }

    public function send(string $token, PushMessage $message): void
    {
        if (preg_match('/^[0-9a-f]{64,200}$/iD', $token) !== 1) {
            throw new CouldNotSendNotification('This is not an APNs device token.');
        }
        if (isset($message->data['aps'])) {
            throw new CouldNotSendNotification('Apple uses the name "aps" itself. Use another name in data().');
        }

        $aps = self::aps($message);
        $visible = $aps !== [];
        $headers = [
            'authorization' => 'bearer ' . $this->token(),
            'content-type' => 'application/json',
            'apns-topic' => $this->topic,
            'apns-push-type' => $visible ? 'alert' : 'background',
            // Apple refuses a background message with a high priority.
            'apns-priority' => $visible ? self::priority($message) : '5',
        ];
        if ($message->ttl !== null) {
            $headers['apns-expiration'] = self::expiration($message->ttl);
        }
        if ($message->collapseKey !== null) {
            $headers['apns-collapse-id'] = $message->collapseKey;
        }

        $payload = [...$message->data, 'aps' => $visible ? $aps : ['content-available' => 1]];
        if ($message->image !== null) {
            $payload['image'] = $message->image;
        }

        $host = $this->sandbox ? 'api.sandbox.push.apple.com' : 'api.push.apple.com';
        $response = $this->http->post(
            "https://{$host}/3/device/{$token}",
            $headers,
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            http2: true,
        );
        if ($response->status === 200) {
            return;
        }

        $reason = $response->json()['reason'] ?? null;
        if ($response->status === 410) {
            throw new DeviceTokenExpired('The app is no longer on this device (APNs).');
        }
        if ($reason === 'ExpiredProviderToken') {
            $this->token = null;
        }

        throw new CouldNotSendNotification(
            "APNs refused the message (HTTP {$response->status}, " . (is_string($reason) ? $reason : 'unknown error') . ')'
        );
    }

    /**
     * @internal
     * @return array<string, mixed>
     */
    public static function aps(PushMessage $message): array
    {
        $aps = [];
        $alert = array_filter(
            ['title' => $message->title, 'body' => $message->body],
            static fn(string $value): bool => $value !== '',
        );
        if ($alert !== []) {
            $aps['alert'] = $alert;
        }
        if ($message->badge !== null) {
            $aps['badge'] = $message->badge;
        }
        if ($message->sound !== null) {
            $aps['sound'] = $message->sound;
        }
        if ($message->image !== null) {
            $aps['mutable-content'] = 1;
        }

        return $aps;
    }

    /** @internal */
    public static function priority(PushMessage $message): string
    {
        return $message->highPriority ? '10' : '5';
    }

    /** @internal */
    public static function expiration(int $ttl): string
    {
        return $ttl === 0 ? '0' : (string) (time() + $ttl);
    }

    private function token(): string
    {
        $now = time();
        if ($this->token === null || $now - $this->signedAt >= self::TOKEN_LIFETIME) {
            $this->token = $this->jwt->sign(['iss' => $this->teamId, 'iat' => $now], ['kid' => $this->keyId]);
            $this->signedAt = $now;
        }

        return $this->token;
    }
}
