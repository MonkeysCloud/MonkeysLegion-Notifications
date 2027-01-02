<?php

declare(strict_types=1);

namespace Tests\Unit;

use MonkeysLegion\Notifications\Channels\SmsChannel;
use MonkeysLegion\Notifications\Contracts\NotifiableInterface;
use MonkeysLegion\Notifications\Contracts\NotificationInterface;
use MonkeysLegion\Notifications\Exceptions\CouldNotSendNotification;
use MonkeysLegion\Notifications\Http\HttpResponse;
use MonkeysLegion\Notifications\Messages\SmsMessage;
use MonkeysLegion\Notifications\Sms\SmsTransportInterface;
use MonkeysLegion\Notifications\Sms\TwilioTransport;
use MonkeysLegion\Notifications\Sms\VonageTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SmsChannelTest extends TestCase
{
    private const string SID = 'AC00000000000000000000000000000000';
    private const string SERVICE = 'MG00000000000000000000000000000000';

    #[Test]
    public function it_cleans_the_number_and_sends_the_message(): void
    {
        $transport = $this->transport();
        new SmsChannel($transport)->send($this->person('+1 (415) 555-0123'), new SmsTestNotification('Hello'));

        self::assertSame([['+14155550123', 'Hello', 'Shop']], $transport->sent);
    }

    #[Test]
    public function it_uses_the_message_of_to_array_without_to_sms(): void
    {
        $transport = $this->transport();
        $notification = $this->createStub(NotificationInterface::class);
        $notification->method('toArray')->willReturn(['message' => 'Plain']);
        new SmsChannel($transport)->send($this->person('+14155550123'), $notification);

        self::assertSame([['+14155550123', 'Plain', null]], $transport->sent);
    }

    #[Test]
    public function a_person_without_a_number_gets_nothing(): void
    {
        $transport = $this->transport();
        new SmsChannel($transport)->send($this->person(null), new SmsTestNotification('Hello'));
        new SmsChannel($transport)->send($this->person(' '), new SmsTestNotification('Hello'));

        self::assertSame([], $transport->sent);
    }

    #[Test]
    #[DataProvider('bad')]
    public function it_refuses_a_bad_number_or_an_empty_text(string $number, string $text): void
    {
        $transport = $this->transport();
        try {
            new SmsChannel($transport)->send($this->person($number), new SmsTestNotification($text));
            self::fail('It was sent.');
        } catch (CouldNotSendNotification $e) {
            self::assertStringNotContainsString($number, $e->getMessage());
        }
        self::assertSame([], $transport->sent);
    }

    /** @return iterable<array{string, string}> */
    public static function bad(): iterable
    {
        yield ['4155550123', 'Hello'];
        yield ['+0155550123', 'Hello'];
        yield ['+1415', 'Hello'];
        yield ['+14155550123;+14155550124', 'Hello'];
        yield ['+14155550123', '  '];
    }

    #[Test]
    public function twilio_gets_the_right_request(): void
    {
        $http = new FakeHttpClient(new HttpResponse(201, '{}'), new HttpResponse(201, '{}'));
        new TwilioTransport(self::SID, 'secret', '+15005550006', $http)->send('+14155550123', new SmsMessage('Hi & bye ñ'));
        new TwilioTransport(self::SID, 'secret', self::SERVICE, $http)->send('+14155550123', new SmsMessage('Hi'));

        $request = $http->requests[0];
        self::assertSame('https://api.twilio.com/2010-04-01/Accounts/' . self::SID . '/Messages.json', $request['url']);
        self::assertSame('Basic ' . base64_encode(self::SID . ':secret'), $request['headers']['Authorization']);
        self::assertSame(['To' => '+14155550123', 'From' => '+15005550006', 'Body' => 'Hi & bye ñ'], $http->form(0));
        self::assertSame(['To' => '+14155550123', 'MessagingServiceSid' => self::SERVICE, 'Body' => 'Hi'], $http->form(1));
    }

    #[Test]
    public function a_twilio_error_names_its_code_but_not_the_number(): void
    {
        $http = new FakeHttpClient(new HttpResponse(400, '{"code":21211,"message":"Invalid To +14155550123"}'));
        $this->expectExceptionObject(new CouldNotSendNotification('Twilio refused the message (HTTP 400, error 21211)'));
        new TwilioTransport(self::SID, 'secret', 'Shop', $http)->send('+14155550123', new SmsMessage('Hi'));
    }

    #[Test]
    public function vonage_gets_the_right_request(): void
    {
        $ok = new HttpResponse(200, '{"message-count":"2","messages":[{"status":"0"},{"status":"0"}]}');
        $http = new FakeHttpClient($ok, $ok, $ok);
        $vonage = new VonageTransport('key', 'secret', 'Shop', $http);
        $vonage->send('+447700900000', new SmsMessage("Price: 5€ [a]{b}~^|\\ Ñandú"));
        $vonage->send('+447700900000', new SmsMessage("Café\nÑandé"));
        $vonage->send('+447700900000', new SmsMessage('猴子')->from('+447700900001'));

        self::assertSame('https://rest.nexmo.com/sms/json', $http->requests[0]['url']);
        self::assertSame(['key', 'secret', 'Shop', '447700900000'], array_slice(array_values($http->form(0)), 0, 4));
        self::assertSame('unicode', $http->form(0)['type'], 'ú is not in the GSM alphabet');
        self::assertSame('text', $http->form(1)['type']);
        self::assertSame('unicode', $http->form(2)['type']);
        self::assertSame('447700900001', $http->form(2)['from']);
    }

    #[Test]
    #[DataProvider('vonageErrors')]
    public function vonage_errors_inside_an_ok_answer_are_seen(HttpResponse $response): void
    {
        $this->expectException(CouldNotSendNotification::class);
        $this->expectExceptionMessage('Vonage refused the message');
        new VonageTransport('key', 'secret', 'Shop', new FakeHttpClient($response))->send('+447700900000', new SmsMessage('Hi'));
    }

    /** @return iterable<array{HttpResponse}> */
    public static function vonageErrors(): iterable
    {
        yield [new HttpResponse(200, '{"messages":[{"status":"0"},{"status":"9","error-text":"Quota"}]}')];
        yield [new HttpResponse(200, '{"messages":[]}')];
        yield [new HttpResponse(200, '<html>')];
        yield [new HttpResponse(500)];
    }

    #[Test]
    public function missing_credentials_are_refused(): void
    {
        foreach ([fn() => new TwilioTransport('', 'x', 'y'), fn() => new TwilioTransport('AC/../x', 'x', 'y'), fn() => new VonageTransport('a', '', 'y')] as $make) {
            try {
                $make();
                self::fail('Accepted.');
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('needs', $e->getMessage());
            }
        }
    }

    private function transport(): SmsTransportInterface&RecordingSms
    {
        return new RecordingSms();
    }

    private function person(?string $number): NotifiableInterface
    {
        return new class($number) implements NotifiableInterface {
            public function __construct(private readonly ?string $number) {}

            public function routeNotificationFor(string $channel): mixed
            {
                return $channel === 'sms' ? $this->number : null;
            }
        };
    }
}

final class RecordingSms implements SmsTransportInterface
{
    /** @var list<array{string, string, string|null}> */
    public array $sent = [];

    public function send(string $to, SmsMessage $message): void
    {
        $this->sent[] = [$to, $message->text, $message->from];
    }
}

final readonly class SmsTestNotification implements NotificationInterface
{
    public function __construct(private string $text) {}

    public function via(NotifiableInterface $notifiable): array
    {
        return ['sms'];
    }

    public function toSms(NotifiableInterface $notifiable): SmsMessage
    {
        return new SmsMessage($this->text)->from('Shop');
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
}
