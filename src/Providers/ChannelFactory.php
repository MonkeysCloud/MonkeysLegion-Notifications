<?php

declare(strict_types=1);

namespace MonkeysLegion\Notifications\Providers;

use MonkeysLegion\Mlc\Config;
use MonkeysLegion\Notifications\Channels\PushChannel;
use MonkeysLegion\Notifications\Channels\SmsChannel;
use MonkeysLegion\Notifications\Push\ApnsTransport;
use MonkeysLegion\Notifications\Push\FcmTransport;
use MonkeysLegion\Notifications\Sms\TwilioTransport;
use MonkeysLegion\Notifications\Sms\VonageTransport;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Makes the SMS and push channels from the configuration.
 *
 * @internal
 */
final readonly class ChannelFactory
{
    public function __construct(private ?Config $config) {}

    public function sms(): SmsChannel
    {
        $driver = $this->value('sms.driver', 'twilio');

        return new SmsChannel(match ($driver) {
            'twilio' => new TwilioTransport(
                $this->value('sms.twilio.account_sid'),
                $this->value('sms.twilio.auth_token'),
                $this->value('sms.twilio.from'),
            ),
            'vonage' => new VonageTransport(
                $this->value('sms.vonage.api_key'),
                $this->value('sms.vonage.api_secret'),
                $this->value('sms.vonage.from'),
            ),
            default => throw new \InvalidArgumentException("The SMS driver \"{$driver}\" is not supported. Use twilio or vonage."),
        });
    }

    public function push(?EventDispatcherInterface $events): PushChannel
    {
        return new PushChannel([
            'fcm' => fn(): FcmTransport => FcmTransport::fromServiceAccount($this->value('push.fcm.credentials')),
            'apns' => fn(): ApnsTransport => new ApnsTransport(
                teamId: $this->value('push.apns.team_id'),
                keyId: $this->value('push.apns.key_id'),
                topic: $this->value('push.apns.topic'),
                // A key in an environment variable often has \n instead of line breaks.
                privateKey: str_replace('\n', "\n", $this->value('push.apns.private_key')),
                sandbox: filter_var($this->value('push.apns.sandbox', 'false'), FILTER_VALIDATE_BOOLEAN),
            ),
        ], $this->value('push.default', 'fcm'), $events);
    }

    /** An unset variable in an .mlc file can arrive as the word "null". */
    private function value(string $path, string $default = ''): string
    {
        $value = $this->config?->get("notifications.{$path}");
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value === '' || $value === 'null' ? $default : $value;
    }
}
