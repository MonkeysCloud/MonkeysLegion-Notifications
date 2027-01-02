<?php

declare(strict_types=1);

namespace MonkeysLegion\Notifications\Http;

final readonly class HttpResponse
{
    public function __construct(
        public int $status,
        public string $body = '',
    ) {}

    /**
     * The body as an array, or an empty array when it is not JSON.
     *
     * @return array<array-key, mixed>
     */
    public function json(): array
    {
        $data = json_decode($this->body, true);

        return is_array($data) ? $data : [];
    }
}
