<?php

declare(strict_types=1);

namespace Tests\Unit;

use MonkeysLegion\Notifications\Channels\PushChannel;
use MonkeysLegion\Notifications\Contracts\NotifiableInterface;
use MonkeysLegion\Notifications\Contracts\NotificationInterface;
use MonkeysLegion\Notifications\Events\PushTokenExpired;
use MonkeysLegion\Notifications\Exceptions\CouldNotSendNotification;
use MonkeysLegion\Notifications\Exceptions\DeviceTokenExpired;
use MonkeysLegion\Notifications\Http\HttpResponse;
use MonkeysLegion\Notifications\Messages\PushMessage;
use MonkeysLegion\Notifications\Push\ApnsTransport;
use MonkeysLegion\Notifications\Push\DeviceToken;
use MonkeysLegion\Notifications\Push\FcmTransport;
use MonkeysLegion\Notifications\Push\Jwt;
use MonkeysLegion\Notifications\Push\PushTransportInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;

final class PushChannelTest extends TestCase
{
    private static string $rsaKey;
    private static string $ecKey;
    private static string $deviceToken;

    public static function setUpBeforeClass(): void
    {
        self::$rsaKey = self::key(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        self::$ecKey = self::key(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        self::$deviceToken = str_repeat('ab', 32);
    }

    // ── Channel ────────────────────────────────────────────────

    #[Test]
    public function every_device_gets_the_message_once_from_its_own_service(): void
    {
        $fcm = new RecordingPush();
        $apns = new RecordingPush();
        $this->channel($fcm, $apns)->send(
            $this->person(['a', DeviceToken::apns('b'), 'a', '', null, DeviceToken::fcm('c')]),
            $this->notification(new PushMessage('Hi')),
        );

        self::assertSame(['a', 'c'], $fcm->sent);
        self::assertSame(['b'], $apns->sent);
    }

    #[Test]
    public function an_expired_token_is_reported_and_a_failure_does_not_stop_the_others(): void
    {
        $fcm = new RecordingPush(['gone' => new DeviceTokenExpired('x'), 'bad' => new \RuntimeException('boom')]);
        $events = $this->createMock(EventDispatcherInterface::class);
        $events->expects($this->once())->method('dispatch')->with(self::callback(
            static fn(object $event): bool => $event instanceof PushTokenExpired && $event->token->token === 'gone'
        ))->willReturnArgument(0);

        try {
            $this->channel($fcm, new RecordingPush(), $events)->send(
                $this->person(['gone', 'bad', 'good']),
                $this->notification(new PushMessage('Hi')),
            );
            self::fail('The failure is hidden.');
        } catch (CouldNotSendNotification $e) {
            self::assertSame('Push failed for 1 of 3 devices: boom', $e->getMessage());
        }
        self::assertSame(['good'], $fcm->sent);
    }

    #[Test]
    public function a_person_without_devices_gets_nothing(): void
    {
        $fcm = new RecordingPush();
        $this->channel($fcm, $fcm)->send($this->person(null), $this->notification(new PushMessage('Hi')));
        $this->channel($fcm, $fcm)->send($this->person([]), $this->notification(new PushMessage('Hi')));
        self::assertSame([], $fcm->sent);
    }

    #[Test]
    public function an_empty_message_or_an_unknown_service_is_refused(): void
    {
        foreach ([['a', new PushMessage()], [new DeviceToken('a', 'other'), new PushMessage('Hi')]] as [$route, $message]) {
            try {
                $this->channel(new RecordingPush(), new RecordingPush())->send($this->person($route), $this->notification($message));
                self::fail('It was sent.');
            } catch (CouldNotSendNotification $e) {
                self::assertMatchesRegularExpression('/no push message|not configured/', $e->getMessage());
            }
        }
    }

    // ── FCM ────────────────────────────────────────────────────

    #[Test]
    public function fcm_signs_in_once_and_sends_the_whole_message(): void
    {
        $http = new FakeHttpClient($this->googleToken('t1'), new HttpResponse(200), new HttpResponse(200));
        $fcm = $this->fcm($http);
        $fcm->send('device', new PushMessage('Title', 'Text ñ')
            ->data(['id' => 7, 'on' => true])->badge(3)->sound()->image('https://a.test/i.png')
            ->ttl(60)->collapseKey('k')->lowPriority());
        $fcm->send('device', new PushMessage('Again'));

        self::assertCount(3, $http->requests);
        self::assertSame('https://oauth2.googleapis.com/token', $http->requests[0]['url']);
        $assertion = $http->form(0)['assertion'];
        self::assertIsString($assertion);
        [$header, $claims] = $this->verify($assertion, self::$rsaKey);
        self::assertSame('RS256', $header['alg']);
        self::assertSame('bot@test.iam', $claims['iss']);
        self::assertSame('https://www.googleapis.com/auth/firebase.messaging', $claims['scope']);

        self::assertSame('https://fcm.googleapis.com/v1/projects/my-app/messages:send', $http->requests[1]['url']);
        self::assertSame('Bearer t1', $http->requests[1]['headers']['Authorization']);
        $message = $http->json(1)['message'] ?? null;
        self::assertIsArray($message);
        self::assertSame('device', $message['token']);
        self::assertSame(['title' => 'Title', 'body' => 'Text ñ', 'image' => 'https://a.test/i.png'], $message['notification']);
        self::assertSame(['id' => '7', 'on' => 'true'], $message['data']);
        self::assertSame([
            'priority' => 'NORMAL',
            'ttl' => '60s',
            'collapse_key' => 'k',
            'notification' => ['sound' => 'default', 'notification_count' => 3],
        ], $message['android']);
        self::assertIsArray($message['apns']);
        self::assertSame(['aps' => ['badge' => 3, 'sound' => 'default', 'mutable-content' => 1]], $message['apns']['payload']);
    }

    #[Test]
    public function fcm_data_without_text_stays_silent(): void
    {
        $http = new FakeHttpClient($this->googleToken('t1'), new HttpResponse(200));
        $this->fcm($http)->send('device', new PushMessage()->data(['sync' => 1]));

        $message = $http->json(1)['message'] ?? null;
        self::assertIsArray($message);
        self::assertArrayNotHasKey('notification', $message);
    }

    #[Test]
    public function fcm_signs_in_again_when_google_ends_the_token(): void
    {
        $http = new FakeHttpClient($this->googleToken('t1'), new HttpResponse(401), $this->googleToken('t2'), new HttpResponse(200));
        $this->fcm($http)->send('device', new PushMessage('Hi'));
        self::assertSame('Bearer t2', $http->requests[3]['headers']['Authorization']);
    }

    #[Test]
    public function fcm_tells_an_expired_device_from_other_errors(): void
    {
        $gone = new HttpResponse(404, '{"error":{"status":"NOT_FOUND","details":[{"errorCode":"UNREGISTERED"}]}}');
        $quota = new HttpResponse(429, '{"error":{"status":"RESOURCE_EXHAUSTED"}}');
        $fcm = $this->fcm(new FakeHttpClient($this->googleToken('t1'), $gone, $quota));
        try {
            $fcm->send('device', new PushMessage('Hi'));
            self::fail('No error.');
        } catch (DeviceTokenExpired) {
        }

        $this->expectException(CouldNotSendNotification::class);
        $this->expectExceptionMessage('FCM refused the message (HTTP 429, RESOURCE_EXHAUSTED)');
        $fcm->send('device', new PushMessage('Hi'));
    }

    #[Test]
    public function a_refused_service_account_is_named(): void
    {
        $this->expectExceptionMessage('Google refused the FCM service account (HTTP 400)');
        $this->fcm(new FakeHttpClient(new HttpResponse(400, '{"error":"invalid_grant"}')))->send('device', new PushMessage('Hi'));
    }

    #[Test]
    public function the_service_account_can_be_a_file(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'fcm');
        self::assertIsString($file);
        file_put_contents($file, $this->serviceAccount());
        try {
            $http = new FakeHttpClient($this->googleToken('t1'), new HttpResponse(200));
            FcmTransport::fromServiceAccount($file, $http)->send('device', new PushMessage('Hi'));
            self::assertCount(2, $http->requests);
        } finally {
            unlink($file);
        }
        $this->expectException(\InvalidArgumentException::class);
        FcmTransport::fromServiceAccount('{"project_id":"a"}');
    }

    // ── APNs ───────────────────────────────────────────────────

    #[Test]
    public function apns_gets_a_signed_request_over_http2(): void
    {
        $http = new FakeHttpClient(new HttpResponse(200), new HttpResponse(200));
        $apns = $this->apns($http);
        $apns->send(self::$deviceToken, new PushMessage('Title', 'Text')->data(['id' => 7])->badge(0)->ttl(0)->collapseKey('k')->image('https://a.test/i.png'));
        $apns->send(self::$deviceToken, new PushMessage()->data(['sync' => 1]));

        $request = $http->requests[0];
        self::assertTrue($request['http2']);
        self::assertSame('https://api.push.apple.com/3/device/' . self::$deviceToken, $request['url']);
        [$header, $claims] = $this->verify(substr($request['headers']['authorization'], 7), self::$ecKey);
        self::assertSame(['alg' => 'ES256', 'kid' => 'KEY1'], $header);
        self::assertSame('TEAM1', $claims['iss']);
        self::assertSame(
            ['com.test.app', 'alert', '10', '0', 'k'],
            array_map(static fn(string $name): string => $request['headers'][$name], ['apns-topic', 'apns-push-type', 'apns-priority', 'apns-expiration', 'apns-collapse-id']),
        );
        self::assertSame([
            'id' => '7',
            'aps' => ['alert' => ['title' => 'Title', 'body' => 'Text'], 'badge' => 0, 'mutable-content' => 1],
            'image' => 'https://a.test/i.png',
        ], $http->json(0));

        // Without text it is a background message, and the signature is used again.
        self::assertSame('background', $http->requests[1]['headers']['apns-push-type']);
        self::assertSame('5', $http->requests[1]['headers']['apns-priority']);
        self::assertSame(['sync' => '1', 'aps' => ['content-available' => 1]], $http->json(1));
        self::assertSame($request['headers']['authorization'], $http->requests[1]['headers']['authorization']);
    }

    #[Test]
    public function apns_tells_an_expired_device_from_other_errors(): void
    {
        $apns = $this->apns(new FakeHttpClient(new HttpResponse(410, '{"reason":"Unregistered"}'), new HttpResponse(400, '{"reason":"BadDeviceToken"}')));
        try {
            $apns->send(self::$deviceToken, new PushMessage('Hi'));
            self::fail('No error.');
        } catch (DeviceTokenExpired) {
        }

        // A token of the other environment gives this error too, so it is not "expired".
        try {
            $apns->send(self::$deviceToken, new PushMessage('Hi'));
            self::fail('No error.');
        } catch (CouldNotSendNotification $e) {
            self::assertNotInstanceOf(DeviceTokenExpired::class, $e);
            self::assertSame('APNs refused the message (HTTP 400, BadDeviceToken)', $e->getMessage());
        }
    }

    #[Test]
    public function apns_refuses_a_token_that_could_change_the_address(): void
    {
        $http = new FakeHttpClient();
        $this->expectException(CouldNotSendNotification::class);
        $this->apns($http)->send('../../' . self::$deviceToken, new PushMessage('Hi'));
    }

    #[Test]
    public function a_key_of_the_wrong_kind_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Jwt(self::$rsaKey, 'ES256');
    }

    /** The numbers in a signature have different lengths, so one signature proves little. */
    #[Test]
    public function es256_signatures_are_always_valid(): void
    {
        $jwt = new Jwt(self::$ecKey, 'ES256');
        for ($i = 0; $i < 600; $i++) {
            $this->verify($jwt->sign(['n' => $i]), self::$ecKey);
        }
    }

    // ── Helpers ────────────────────────────────────────────────

    /** @param array<string, int|string> $options */
    private static function key(array $options): string
    {
        $key = openssl_pkey_new($options);
        self::assertNotFalse($key);
        openssl_pkey_export($key, $pem);
        self::assertIsString($pem);

        return $pem;
    }

    /** @return array{array<array-key, mixed>, array<array-key, mixed>} */
    private function verify(string $jwt, string $privateKey): array
    {
        $parts = explode('.', $jwt);
        self::assertCount(3, $parts);
        $decode = static fn(string $part): string => (string) base64_decode(strtr($part, '-_', '+/'));
        $signature = $decode($parts[2]);

        $key = openssl_pkey_get_private($privateKey);
        self::assertNotFalse($key);
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);
        if ($details['type'] === OPENSSL_KEYTYPE_EC) {
            self::assertSame(64, strlen($signature));
            $number = static function (string $raw): string {
                $raw = ltrim($raw, "\0");
                $raw = ord($raw[0] ?? "\0") > 127 ? "\0" . $raw : $raw;
                return "\x02" . pack('C', strlen($raw)) . $raw;
            };
            $body = $number(substr($signature, 0, 32)) . $number(substr($signature, 32));
            $signature = "\x30" . pack('C', strlen($body)) . $body;
        }
        self::assertIsString($details['key']);
        self::assertSame(1, openssl_verify("{$parts[0]}.{$parts[1]}", $signature, $details['key'], OPENSSL_ALGO_SHA256));

        $header = json_decode($decode($parts[0]), true);
        $claims = json_decode($decode($parts[1]), true);
        self::assertIsArray($header);
        self::assertIsArray($claims);

        return [$header, $claims];
    }

    private function serviceAccount(): string
    {
        return json_encode([
            'project_id' => 'my-app',
            'client_email' => 'bot@test.iam',
            'private_key' => self::$rsaKey,
            'token_uri' => 'https://elsewhere.test/',
        ], JSON_THROW_ON_ERROR);
    }

    private function fcm(FakeHttpClient $http): FcmTransport
    {
        return FcmTransport::fromServiceAccount($this->serviceAccount(), $http);
    }

    private function apns(FakeHttpClient $http): ApnsTransport
    {
        return new ApnsTransport('TEAM1', 'KEY1', 'com.test.app', self::$ecKey, false, $http);
    }

    private function googleToken(string $token): HttpResponse
    {
        return new HttpResponse(200, json_encode(['access_token' => $token, 'expires_in' => 3599], JSON_THROW_ON_ERROR));
    }

    private function channel(PushTransportInterface $fcm, PushTransportInterface $apns, ?EventDispatcherInterface $events = null): PushChannel
    {
        return new PushChannel(['fcm' => static fn() => $fcm, 'apns' => static fn() => $apns], 'fcm', $events);
    }

    private function person(mixed $route): NotifiableInterface
    {
        return new class($route) implements NotifiableInterface {
            public function __construct(private readonly mixed $route) {}

            public function routeNotificationFor(string $channel): mixed
            {
                return $channel === 'push' ? $this->route : null;
            }
        };
    }

    private function notification(PushMessage $message): NotificationInterface
    {
        return new readonly class($message) implements NotificationInterface {
            public function __construct(private PushMessage $message) {}

            public function via(NotifiableInterface $notifiable): array
            {
                return ['push'];
            }

            public function toPush(NotifiableInterface $notifiable): PushMessage
            {
                return $this->message;
            }

            public function toArray(NotifiableInterface $notifiable): array
            {
                return [];
            }

            public function toDatabase(NotifiableInterface $notifiable): array
            {
                return [];
            }

            public function toMail(NotifiableInterface $notifiable): mixed
            {
                return null;
            }
        };
    }
}

final class RecordingPush implements PushTransportInterface
{
    /** @var list<string> */
    public array $sent = [];

    /** @param array<string, \Exception> $errors By token. */
    public function __construct(private readonly array $errors = []) {}

    public function send(string $token, PushMessage $message): void
    {
        if (isset($this->errors[$token])) {
            throw $this->errors[$token];
        }
        $this->sent[] = $token;
    }
}
