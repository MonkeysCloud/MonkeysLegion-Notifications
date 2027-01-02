<?php

declare(strict_types=1);

namespace Tests\Unit;

use MonkeysLegion\DI\Container;
use MonkeysLegion\Events\ListenerProvider;
use MonkeysLegion\Mlc\Config;
use MonkeysLegion\Notifications\Contracts\NotifiableInterface;
use MonkeysLegion\Notifications\Contracts\NotificationInterface;
use MonkeysLegion\Notifications\Exceptions\CouldNotSendNotification;
use MonkeysLegion\Notifications\Http\CurlHttpClient;
use MonkeysLegion\Notifications\Providers\NotificationServiceProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** From the configuration to the channel, up to the point where a message would go out. */
final class ChannelConfigurationTest extends TestCase
{
    #[Test]
    public function channels_are_made_when_they_are_used_and_name_what_is_missing(): void
    {
        $manager = $this->manager(['channels' => ['sms', 'push'], 'sms' => ['driver' => 'null']]);
        self::assertSame('Twilio needs an account SID (AC...) and an auth token.', $this->errorOf($manager, 'sms'));
        self::assertStringContainsString('service account file cannot be read', $this->errorOf($manager, 'push'));

        $manager = $this->manager([
            'channels' => ['sms', 'push'],
            'sms' => ['driver' => 'vonage'],
            'push' => ['default' => 'apns', 'apns' => ['team_id' => 'T', 'key_id' => 'K', 'topic' => 'app', 'sandbox' => true]],
        ]);
        self::assertSame('Vonage needs an API key and an API secret.', $this->errorOf($manager, 'sms'));
        self::assertStringContainsString('APNs key file cannot be read', $this->errorOf($manager, 'push'));

        self::assertStringContainsString('"pigeon" is not supported', $this->errorOf(
            $this->manager(['channels' => ['sms'], 'sms' => ['driver' => 'pigeon']]),
            'sms',
        ));
    }

    #[Test]
    public function channels_that_are_not_enabled_do_not_exist(): void
    {
        self::assertSame('Driver [sms] not supported.', $this->errorOf($this->manager([]), 'sms'));
    }

    #[Test]
    public function the_http_client_reports_a_dead_service_without_the_full_address(): void
    {
        try {
            new CurlHttpClient(1)->post('http://127.0.0.1:1/device/secret-token', [], '');
            self::fail('There was an answer.');
        } catch (CouldNotSendNotification $e) {
            self::assertStringStartsWith('No answer from 127.0.0.1: ', $e->getMessage());
            self::assertStringNotContainsString('secret-token', $e->getMessage());
        }

        $this->expectExceptionMessage('has a line break');
        new CurlHttpClient(1)->post('http://127.0.0.1:1/', ['a' => "b\r\nc: d"], '');
    }

    /** @param array<string, mixed> $settings */
    private function manager(array $settings): \MonkeysLegion\Notifications\NotificationManager
    {
        Container::setInstance(new Container([ListenerProvider::class => new ListenerProvider()]));
        new NotificationServiceProvider()->register(config: new Config(['notifications' => $settings]));

        return NotificationServiceProvider::getManager();
    }

    private function errorOf(\MonkeysLegion\Notifications\NotificationManager $manager, string $channel): string
    {
        $person = new class implements NotifiableInterface {
            public function routeNotificationFor(string $channel): mixed
            {
                return $channel === 'sms' ? '+14155550123' : ['token'];
            }
        };
        $notification = $this->createStub(NotificationInterface::class);
        $notification->method('via')->willReturn([$channel]);
        $notification->method('toArray')->willReturn(['message' => 'Hi']);

        try {
            $manager->send($person, $notification);
        } catch (\Exception $e) {
            return $e->getMessage();
        }
        self::fail('It was sent.');
    }
}
