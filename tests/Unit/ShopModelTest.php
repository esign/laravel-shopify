<?php

namespace Esign\LaravelShopify\Tests\Unit;

use Esign\LaravelShopify\Models\Shop;
use Esign\LaravelShopify\Tests\TestCase;
use Illuminate\Support\Carbon;
use Shopify\App\Types\TokenExchangeAccessToken;

class ShopModelTest extends TestCase
{
    /** @test */
    public function it_creates_a_shop_with_required_attributes()
    {
        $shop = Shop::create([
            'domain' => 'test-shop.myshopify.com',
            'access_token' => 'shpat_test_token',
            'installed_at' => now(),
        ]);

        $this->assertDatabaseHas('shops', [
            'domain' => 'test-shop.myshopify.com',
        ]);

        $this->assertNotNull($shop->installed_at);
    }

    /** @test */
    public function it_stores_access_token_as_plain_text()
    {
        $plainToken = 'shpat_test_token_123';

        $shop = Shop::create([
            'domain' => 'test-shop.myshopify.com',
            'access_token' => $plainToken,
            'installed_at' => now(),
        ]);

        // Token should be stored as plain text in database
        $raw = $this->app['db']->table('shops')->where('id', $shop->id)->first();
        $this->assertEquals($plainToken, $raw->access_token);

        // And should be accessible as expected
        $this->assertEquals($plainToken, $shop->access_token);
    }

    /** @test */
    public function it_marks_shop_as_uninstalled()
    {
        $shop = $this->createShop();

        $shop->markAsUninstalled();

        $this->assertSoftDeleted('shops', ['id' => $shop->id]);
        $this->assertNotNull($shop->fresh()?->uninstalled_at);
    }

    /** @test */
    public function it_marks_shop_as_reinstalled()
    {
        $shop = $this->createShop();
        $shop->markAsUninstalled();

        $this->assertTrue($shop->trashed());

        $shop->markAsReinstalled();

        $this->assertFalse($shop->fresh()->trashed());
        $this->assertNotNull($shop->installed_at);
        $this->assertNull($shop->uninstalled_at);
    }

    /** @test */
    public function it_checks_if_shop_is_installed()
    {
        $shop = $this->createShop();

        $this->assertTrue($shop->isInstalled());

        $shop->markAsUninstalled();

        $this->assertFalse($shop->isInstalled());
    }

    /** @test */
    public function it_has_correct_fillable_attributes()
    {
        $shop = new Shop;

        $this->assertEquals([
            'domain',
            'access_token',
            'access_token_expires_at',
            'refresh_token',
            'refresh_token_expires_at',
            'access_token_last_refreshed_at',
            'installed_at',
            'uninstalled_at',
        ], $shop->getFillable());
    }

    /** @test */
    public function it_casts_dates_correctly()
    {
        $shop = $this->createShop([
            'installed_at' => now(),
            'uninstalled_at' => now()->addDays(30),
        ]);

        $this->assertInstanceOf(\Carbon\Carbon::class, $shop->installed_at);
        $this->assertInstanceOf(\Carbon\Carbon::class, $shop->uninstalled_at);
    }

    /** @test */
    public function it_stores_token_expiry_dates_in_the_app_timezone()
    {
        config(['app.timezone' => 'Europe/Brussels']);
        date_default_timezone_set('Europe/Brussels');
        Carbon::setTestNow(Carbon::parse('2026-12-11T09:34:20Z'));

        $shop = Shop::create([
            'domain' => 'test-shop.myshopify.com',
            'access_token' => 'shpua_old',
            'installed_at' => now(),
        ]);

        // Shopify returns UTC: valid for one hour, refresh token for 90 days.
        $shop->storeAccessToken(new TokenExchangeAccessToken(
            accessMode: 'offline',
            shop: 'test-shop',
            token: 'shpua_new',
            expires: '2026-12-11T10:34:20Z',
            scope: 'read_products',
            refreshToken: 'shprt_new',
            refreshTokenExpires: '2027-03-11T09:34:20Z',
            user: null,
        ));

        $raw = $this->app['db']->table('shops')->where('id', $shop->id)->first();
        $this->assertSame('2026-12-11 11:34:20', $raw->access_token_expires_at);
        $this->assertSame('2027-03-11 10:34:20', $raw->refresh_token_expires_at);

        $shop->refresh();
        $this->assertTrue($shop->access_token_expires_at->equalTo(Carbon::parse('2026-12-11T10:34:20Z')));
        $this->assertTrue($shop->access_token_expires_at->isFuture());
        $this->assertFalse($shop->isRefreshTokenExpired());

        date_default_timezone_set('UTC');
        Carbon::setTestNow();
    }

    /** @test */
    public function it_stores_no_expiry_for_a_non_expiring_token()
    {
        $shop = Shop::create([
            'domain' => 'test-shop.myshopify.com',
            'access_token' => 'shpca_old',
            'installed_at' => now(),
        ]);

        $shop->storeAccessToken(new TokenExchangeAccessToken(
            accessMode: 'offline',
            shop: 'test-shop',
            token: 'shpca_new',
            expires: null,
            scope: 'read_products',
            refreshToken: null,
            refreshTokenExpires: null,
            user: null,
        ));

        $shop->refresh();
        $this->assertNull($shop->access_token_expires_at);
        $this->assertNull($shop->refresh_token_expires_at);
    }
}
