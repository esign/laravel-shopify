<?php

namespace Esign\LaravelShopify\Support;

use Illuminate\Http\Request;

class ShopifyRequest
{
    /**
     * Convert a Laravel request to the array format the official
     * shopify/shopify-app-php library expects.
     */
    public static function fromLaravelRequest(Request $request): array
    {
        $body = $request->getContent();

        return [
            // Pass Laravel's header lists unchanged: since shopify-app-php 1.1.1
            // the library reads a one-value list as that value and rejects a
            // repeated Authorization or HMAC header. Joining the values would
            // hide such a duplicate.
            'headers' => $request->headers->all(),
            // Session-token verifiers read 'rawBody'; HMAC verifiers
            // (webhooks, flow actions) read 'body'. Provide both.
            'rawBody' => $body,
            'body' => $body,
            'url' => $request->fullUrl(),
            'method' => $request->method(),
            'searchParams' => $request->query->all(),
        ];
    }
}
