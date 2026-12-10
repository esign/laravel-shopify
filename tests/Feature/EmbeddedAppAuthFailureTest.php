<?php

namespace Esign\LaravelShopify\Tests\Feature;

use Esign\LaravelShopify\Exceptions\ShopifyAuthenticationException;
use Esign\LaravelShopify\Exceptions\ShopifyAuthenticationExceptionHandler;
use Esign\LaravelShopify\Tests\TestCase;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EmbeddedAppAuthFailureTest extends TestCase
{
    private function render(string $uri, array $headers = []): Response
    {
        $request = Request::create($uri, 'GET');
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        return app(ShopifyAuthenticationExceptionHandler::class)->render(
            new ShopifyAuthenticationException('embedded-app', 'Embedded app without id_token'),
            $request
        );
    }

    private function assertRedirectsToTokenRefreshFor(string $shop, Response $response): void
    {
        $this->assertSame(302, $response->getStatusCode());
        $location = $response->headers->get('Location');
        $this->assertStringContainsString('/shopify/auth/token-refresh', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame($shop, $query['shop'] ?? null);
        $this->assertNotEmpty($query['shopify-reload'] ?? null);
    }

    public function test_document_request_with_shop_redirects_to_token_refresh(): void
    {
        $response = $this->render('/orders?shop=test-shop.myshopify.com&host=abc');

        $this->assertRedirectsToTokenRefreshFor('test-shop.myshopify.com', $response);
    }

    public function test_document_request_without_shop_uses_the_shop_from_host(): void
    {
        $host = rtrim(base64_encode('admin.shopify.com/store/test-shop'), '=');

        $response = $this->render('/orders?host='.$host);

        $this->assertRedirectsToTokenRefreshFor('test-shop.myshopify.com', $response);
    }

    public function test_document_request_accepts_the_legacy_host_format(): void
    {
        $host = base64_encode('test-shop.myshopify.com/admin');

        $response = $this->render('/?host='.urlencode($host));

        $this->assertRedirectsToTokenRefreshFor('test-shop.myshopify.com', $response);
    }

    public function test_inertia_or_livewire_style_requests_still_redirect(): void
    {
        // X-Requested-With without a JSON Accept header is not a JSON request:
        // keep the old behaviour instead of failing early.
        $response = $this->render('/orders?shop=test-shop.myshopify.com', [
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'text/html, application/xhtml+xml',
        ]);

        $this->assertRedirectsToTokenRefreshFor('test-shop.myshopify.com', $response);
    }

    public function test_document_request_without_any_shop_answers_400(): void
    {
        $response = $this->render('/');

        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringContainsString('Authentication failed', $response->getContent());
    }

    public function test_invalid_shop_and_host_answer_400(): void
    {
        $response = $this->render('/?shop=evil.com&host='.base64_encode('evil.com/admin'));

        $this->assertSame(400, $response->getStatusCode());
    }

    public function test_json_request_without_authorization_answers_401_with_retry_header(): void
    {
        $response = $this->render('/api/orders?shop=test-shop.myshopify.com', [
            'Accept' => 'application/json',
        ]);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('1', $response->headers->get('X-Shopify-Retry-Invalid-Session-Request'));
    }

    public function test_request_with_authorization_answers_401_with_retry_header(): void
    {
        $response = $this->render('/api/orders', ['Authorization' => 'Bearer expired']);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('1', $response->headers->get('X-Shopify-Retry-Invalid-Session-Request'));
    }
}
