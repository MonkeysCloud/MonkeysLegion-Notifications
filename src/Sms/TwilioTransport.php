<?php

declare(strict_types=1);

namespace MonkeysLegion\Notifications\Sms;

use MonkeysLegion\Notifications\Exceptions\CouldNotSendNotification;
use MonkeysLegion\Notifications\Http\CurlHttpClient;
use MonkeysLegion\Notifications\Http\HttpClientInterface;
use MonkeysLegion\Notifications\Messages\SmsMessage;

final readonly class TwilioTransport implements SmsTransportInterface
{
    /**
     * @param string $from A number, a sender name, or the ID of a messaging service (MG...).
     */
    public function __construct(
        private string $accountSid,
        #[\SensitiveParameter]
        private string $authToken,
        private string $from,
        private HttpClientInterface $http = new CurlHttpClient(),
    ) {
        if (preg_match('/^AC[0-9a-f]{32}$/iD', $accountSid) !== 1 || $authToken === '') {
            throw new \InvalidArgumentException('Twilio needs an account SID (AC...) and an auth token.');
        }
    }

    public function send(string $to, SmsMessage $message): void
    {
        $from = $message->from ?? $this->from;
        if ($from === '') {
            throw new CouldNotSendNotification('Twilio needs a sender.');
        }

        $isService = preg_match('/^MG[0-9a-f]{32}$/iD', $from) === 1;
        $response = $this->http->post(
            "https://api.twilio.com/2010-04-01/Accounts/{$this->accountSid}/Messages.json",
            [
                'Authorization' => 'Basic ' . base64_encode("{$this->accountSid}:{$this->authToken}"),
                'Content-Type' => 'application/x-www-form-urlencoded',
            ],
            http_build_query([
                'To' => $to,
                $isService ? 'MessagingServiceSid' : 'From' => $from,
                'Body' => $message->text,
            ]),
        );

        if ($response->status < 200 || $response->status >= 300) {
            $code = $response->json()['code'] ?? null;
            // Twilio's own text can repeat the phone number, so give its error code only.
            throw new CouldNotSendNotification(
                "Twilio refused the message (HTTP {$response->status}" . (is_int($code) ? ", error {$code})" : ')')
            );
        }
    }
}
