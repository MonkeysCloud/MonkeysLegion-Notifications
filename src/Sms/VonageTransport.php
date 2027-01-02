<?php

declare(strict_types=1);

namespace MonkeysLegion\Notifications\Sms;

use MonkeysLegion\Notifications\Exceptions\CouldNotSendNotification;
use MonkeysLegion\Notifications\Http\CurlHttpClient;
use MonkeysLegion\Notifications\Http\HttpClientInterface;
use MonkeysLegion\Notifications\Messages\SmsMessage;

final readonly class VonageTransport implements SmsTransportInterface
{
    /** The characters that fit in a normal message. Others need the "unicode" type. */
    private const string GSM = '/^[@£$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !"#¤%&\'()*+,\-.\/0-9:;<=>?¡A-ZÄÖÑÜ§¿a-zäöñüà^{}\\\\\[~\]|€]*$/uD';

    /**
     * @param string $from A number or a sender name.
     */
    public function __construct(
        private string $apiKey,
        #[\SensitiveParameter]
        private string $apiSecret,
        private string $from,
        private HttpClientInterface $http = new CurlHttpClient(),
    ) {
        if ($apiKey === '' || $apiSecret === '') {
            throw new \InvalidArgumentException('Vonage needs an API key and an API secret.');
        }
    }

    public function send(string $to, SmsMessage $message): void
    {
        $from = $message->from ?? $this->from;
        if ($from === '') {
            throw new CouldNotSendNotification('Vonage needs a sender.');
        }

        $response = $this->http->post(
            'https://rest.nexmo.com/sms/json',
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            http_build_query([
                'api_key' => $this->apiKey,
                'api_secret' => $this->apiSecret,
                'from' => ltrim($from, '+'),
                'to' => ltrim($to, '+'),
                'text' => $message->text,
                'type' => preg_match(self::GSM, $message->text) === 1 ? 'text' : 'unicode',
            ]),
        );

        // Vonage answers 200 for errors too. A long message has one entry for each part.
        $parts = $response->json()['messages'] ?? null;
        if ($response->status !== 200 || !is_array($parts) || $parts === []) {
            throw new CouldNotSendNotification("Vonage refused the message (HTTP {$response->status})");
        }
        foreach ($parts as $part) {
            $status = is_array($part) ? ($part['status'] ?? null) : null;
            if ($status !== '0') {
                throw new CouldNotSendNotification(
                    'Vonage refused the message (status ' . (is_string($status) ? $status : 'unknown') . ')'
                );
            }
        }
    }
}
