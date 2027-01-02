<?php

declare(strict_types=1);

namespace MonkeysLegion\Notifications\Http;

use CurlHandle;
use MonkeysLegion\Notifications\Exceptions\CouldNotSendNotification;

/** Keeps its connection, so many messages to one service need one handshake. */
final class CurlHttpClient implements HttpClientInterface
{
    private ?CurlHandle $handle = null;

    public function __construct(private readonly int $timeout = 10) {}

    public function post(string $url, array $headers, string $body, bool $http2 = false): HttpResponse
    {
        if ($url === '') {
            throw new CouldNotSendNotification('There is no address to send to.');
        }
        if ($http2 && !self::speaksHttp2()) {
            throw new CouldNotSendNotification('This service needs a cURL extension with HTTP/2.');
        }

        $lines = [];
        foreach ($headers as $name => $value) {
            if (strpbrk($name . $value, "\r\n") !== false) {
                throw new CouldNotSendNotification("The header {$name} has a line break.");
            }
            $lines[] = "{$name}: {$value}";
        }

        $handle = $this->handle ??= curl_init();
        curl_reset($handle);
        curl_setopt_array($handle, [
            CURLOPT_URL => $url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => min(5, $this->timeout),
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTP_VERSION => $http2 ? CURL_HTTP_VERSION_2_0 : CURL_HTTP_VERSION_NONE,
        ]);

        $response = curl_exec($handle);
        if (!is_string($response)) {
            // The URL can hold a device token, so name only the host.
            $host = parse_url($url, PHP_URL_HOST);
            throw new CouldNotSendNotification(sprintf('No answer from %s: %s', is_string($host) ? $host : 'the service', curl_error($handle)));
        }

        return new HttpResponse(curl_getinfo($handle, CURLINFO_RESPONSE_CODE), $response);
    }

    private static function speaksHttp2(): bool
    {
        $features = (curl_version() ?: [])['features'] ?? 0;

        return is_int($features) && ($features & CURL_VERSION_HTTP2) !== 0;
    }
}
