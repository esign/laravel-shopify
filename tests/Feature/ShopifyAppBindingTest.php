<?php

namespace Esign\LaravelShopify\Tests\Feature;

use Esign\LaravelShopify\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopify\App\ShopifyApp;

class ShopifyAppBindingTest extends TestCase
{
    /**
     * The library throws on a non-boolean opensslVersionWarning, while env()
     * returns strings for values like "0" and "1".
     */
    #[DataProvider('opensslVersionWarningValues')]
    public function test_it_resolves_with_any_openssl_version_warning_value(mixed $value): void
    {
        config(['shopify.openssl_version_warning' => $value]);

        $this->assertInstanceOf(ShopifyApp::class, app(ShopifyApp::class));
    }

    public static function opensslVersionWarningValues(): array
    {
        return [[true], [false], ['1'], ['0']];
    }
}
