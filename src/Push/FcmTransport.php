<?php

declare(strict_types=1);

namespace MonkeysLegion\Notifications\Push;

use MonkeysLegion\Notifications\Exceptions\CouldNotSendNotification;
use MonkeysLegion\Notifications\Exceptions\DeviceTokenExpired;
use MonkeysLegion\Notifications\Http\CurlHttpClient;
use MonkeysLegion\Notifications\Http\HttpClientInterface;
use MonkeysLegion\Notifications\Http\HttpResponse;
use MonkeysLegion\Notifications\Messages\PushMessage;

/** Firebase Cloud Messaging, HTTP v1: Android, web, and Apple devices that use Firebase. */
final class FcmTransport implements PushTransportInterface
{
    private const string TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const string SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    private readonly Jwt $jwt;
    private ?string $accessToken = null;
    private int $expiresAt = 0;

    public function __construct(
        private readonly string $projectId,
        private readonly string $clientEmail,
        #[\SensitiveParameter]
        string $privateKey,
        private readonly HttpClientInterface $http = new CurlHttpClient(),
    ) {
        if (preg_match('/^[a-z0-9:.\-]+$/D', $projectId) !== 1 || $clientEmail === '') {
            throw new \InvalidArgumentException('FCM needs the project ID and the email of a service account.');
        }
        $this->jwt = new Jwt($privateKey, 'RS256');
    }

    /**
     * @param string $credentials The service account file from the Firebase console, or its content.
     */
    public static function fromServiceAccount(
        #[\SensitiveParameter]
        string $credentials,
        HttpClientInterface $http = new CurlHttpClient(),
    ): self {
        if (!str_starts_with(ltrim($credentials), '{')) {
            $content = is_file($credentials) ? file_get_contents($credentials) : false;
            if ($content === false) {
                throw new \InvalidArgumentException('The FCM service account file cannot be read.');
            }
            $credentials = $content;
        }

        $account = json_decode($credentials, true);
        $account = is_array($account) ? $account : [];
        $values = [];
        foreach (['project_id', 'client_email', 'private_key'] as $name) {
            $value = $account[$name] ?? null;
            if (!is_string($value) || $value === '') {
                throw new \InvalidArgumentException("The FCM service account has no {$name}.");
            }
            $values[] = $value;
        }

        return new self($values[0], $values[1], $values[2], $http);
    }

    public function send(string $token, PushMessage $message): void
    {
        $body = json_encode(
            ['message' => ['token' => $token, ...$this->payload($message)]],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );

        $response = $this->post($body);
        if ($response->status === 401) {
            // Google can end an access token early. The message was not sent, so try once more.
            $this->accessToken = null;
            $response = $this->post($body);
        }
        if ($response->status === 200) {
            return;
        }

        $code = $this->errorCode($response);
        if ($code === 'UNREGISTERED') {
            throw new DeviceTokenExpired('The app is no longer on this device (FCM).');
        }

        throw new CouldNotSendNotification("FCM refused the message (HTTP {$response->status}, {$code})");
    }

    private function post(string $body): HttpResponse
    {
        return $this->http->post(
            "https://fcm.googleapis.com/v1/projects/{$this->projectId}/messages:send",
            ['Authorization' => 'Bearer ' . $this->accessToken(), 'Content-Type' => 'application/json'],
            $body,
        );
    }

    /** @return array<string, mixed> */
    private function payload(PushMessage $message): array
    {
        $notification = array_filter(
            ['title' => $message->title, 'body' => $message->body, 'image' => $message->image],
            static fn(?string $value): bool => $value !== null && $value !== '',
        );

        $androidNotification = [];
        if ($notification !== []) {
            $androidNotification = array_filter(
                ['sound' => $message->sound, 'notification_count' => $message->badge],
                static fn(int|string|null $value): bool => $value !== null,
            );
        }
        $android = ['priority' => $message->highPriority ? 'HIGH' : 'NORMAL'];
        $headers = ['apns-priority' => ApnsTransport::priority($message)];
        if ($message->ttl !== null) {
            $android['ttl'] = $message->ttl . 's';
            $headers['apns-expiration'] = ApnsTransport::expiration($message->ttl);
        }
        if ($message->collapseKey !== null) {
            $android['collapse_key'] = $message->collapseKey;
            $headers['apns-collapse-id'] = $message->collapseKey;
        }
        if ($androidNotification !== []) {
            $android['notification'] = $androidNotification;
        }

        // Firebase adds the title and the body for Apple devices itself.
        $aps = ApnsTransport::aps($message);
        unset($aps['alert']);
        $apns = ['headers' => $headers];
        if ($aps !== []) {
            $apns['payload'] = ['aps' => $aps];
        }

        $payload = ['android' => $android, 'apns' => $apns];
        if ($notification !== []) {
            $payload['notification'] = $notification;
        }
        if ($message->data !== []) {
            $payload['data'] = $message->data;
        }

        return $payload;
    }

    private function accessToken(): string
    {
        $now = time();
        if ($this->accessToken !== null && $now < $this->expiresAt) {
            return $this->accessToken;
        }

        $response = $this->http->post(
            self::TOKEN_URL,
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            http_build_query([
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $this->jwt->sign([
                    'iss' => $this->clientEmail,
                    'scope' => self::SCOPE,
                    'aud' => self::TOKEN_URL,
                    'iat' => $now,
                    'exp' => $now + 3600,
                ], ['typ' => 'JWT']),
            ]),
        );

        $data = $response->json();
        $token = $data['access_token'] ?? null;
        if ($response->status !== 200 || !is_string($token) || $token === '') {
            throw new CouldNotSendNotification("Google refused the FCM service account (HTTP {$response->status})");
        }

        $lifetime = $data['expires_in'] ?? null;
        $this->expiresAt = $now + (is_int($lifetime) ? $lifetime : 3600) - 60;

        return $this->accessToken = $token;
    }

    private function errorCode(HttpResponse $response): string
    {
        $error = $response->json()['error'] ?? null;
        if (!is_array($error)) {
            return 'unknown error';
        }

        foreach (is_array($error['details'] ?? null) ? $error['details'] : [] as $detail) {
            if (is_array($detail) && is_string($detail['errorCode'] ?? null)) {
                return $detail['errorCode'];
            }
        }

        return is_string($error['status'] ?? null) ? $error['status'] : 'unknown error';
    }
}
