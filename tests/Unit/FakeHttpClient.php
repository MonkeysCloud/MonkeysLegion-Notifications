<?php

declare(strict_types=1);

namespace Tests\Unit;

use MonkeysLegion\Notifications\Http\HttpClientInterface;
use MonkeysLegion\Notifications\Http\HttpResponse;

final class FakeHttpClient implements HttpClientInterface
{
    /** @var list<array{url: string, headers: array<string, string>, body: string, http2: bool}> */
    public array $requests = [];

    /** @var list<HttpResponse> */
    private array $responses;

    public function __construct(HttpResponse ...$responses)
    {
        $this->responses = array_values($responses);
    }

    public function post(string $url, array $headers, string $body, bool $http2 = false): HttpResponse
    {
        $this->requests[] = ['url' => $url, 'headers' => $headers, 'body' => $body, 'http2' => $http2];

        return array_shift($this->responses) ?? throw new \LogicException('There is no answer left.');
    }

    /** @return array<array-key, mixed> */
    public function form(int $request): array
    {
        parse_str($this->requests[$request]['body'], $form);

        return $form;
    }

    /** @return array<array-key, mixed> */
    public function json(int $request): array
    {
        $data = json_decode($this->requests[$request]['body'], true, 512, JSON_THROW_ON_ERROR);

        return is_array($data) ? $data : [];
    }
}
