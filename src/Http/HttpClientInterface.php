<?php

declare(strict_types=1);

namespace MonkeysLegion\Notifications\Http;

use MonkeysLegion\Notifications\Exceptions\CouldNotSendNotification;

/** Sends the requests of the SMS and push services. Replace it in tests. */
interface HttpClientInterface
{
    /**
     * @param array<string, string> $headers
     * @param bool                  $http2   The service only speaks HTTP/2.
     *
     * @throws CouldNotSendNotification When there is no answer.
     */
    public function post(string $url, array $headers, string $body, bool $http2 = false): HttpResponse;
}
