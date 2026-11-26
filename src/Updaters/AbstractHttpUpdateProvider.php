<?php

namespace Amplify\System\Cms\Updaters;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

abstract class AbstractHttpUpdateProvider
{
    protected function http(array $credentials = []): PendingRequest
    {
        return Http::timeout( 20)
            ->acceptJson()
            ->retry(2, 300, throw: false);
    }

    protected function responseBody($response): array
    {
        return [
            'status_code' => $response->status(),
            'headers' => collect($response->headers())
                ->except(['Set-Cookie', 'Authorization'])
                ->all(),
            'body' => $response->json() ?? $response->body(),
        ];
    }
}
