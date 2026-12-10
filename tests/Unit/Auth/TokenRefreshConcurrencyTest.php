<?php

namespace Esign\LaravelShopify\Tests\Unit\Auth;

use Esign\LaravelShopify\Auth\TokenRefreshService;
use Esign\LaravelShopify\GraphQL\Client;
use Esign\LaravelShopify\GraphQL\Contracts\Query;
use Esign\LaravelShopify\Models\Shop;
use Esign\LaravelShopify\Tests\TestCase;
use Illuminate\Cache\ArrayLock;
use Illuminate\Cache\ArrayStore;
use Illuminate\Support\Facades\Cache;
use Mockery;
use RuntimeException;
use Shopify\App\ShopifyApp;
use Shopify\App\Types\GQLResult;
use Shopify\App\Types\Log as ShopifyLog;
use Shopify\App\Types\ResponseInfo;
use Shopify\App\Types\TokenExchangeAccessToken;
use Shopify\App\Types\TokenExchangeResult;

/**
 * Refreshes from several processes for the same shop: a stale model must
 * never refresh with a rotated refresh token, and a rejected refresh must
 * never wipe a token another process stored in the meantime.
 */
class TokenRefreshConcurrencyTest extends TestCase
{
    private function shopifyApp(): Mockery\MockInterface
    {
        $mock = Mockery::mock(ShopifyApp::class);
        $this->app->instance(ShopifyApp::class, $mock);

        return $mock;
    }

    private function expiringShop(array $attributes = []): Shop
    {
        return $this->createShop(array_merge([
            'access_token' => 'shpca_old',
            'access_token_expires_at' => now()->subMinute(),
            'refresh_token' => 'shprt_old',
            'refresh_token_expires_at' => now()->addDays(60),
        ], $attributes));
    }

    /** Another process stores a new pair for the same row. */
    private function storeElsewhere(Shop $shop, string $suffix = 'other'): void
    {
        Shop::query()->whereKey($shop->getKey())->update([
            'access_token' => 'shpca_'.$suffix,
            'access_token_expires_at' => now()->addHour(),
            'refresh_token' => 'shprt_'.$suffix,
            'refresh_token_expires_at' => now()->addDays(90),
        ]);
    }

    private function refreshResult(string $code, ?string $token = null): TokenExchangeResult
    {
        return new TokenExchangeResult(
            ok: $code === 'success',
            shop: 'test-shop.myshopify.com',
            accessToken: $token === null ? null : new TokenExchangeAccessToken(
                accessMode: 'offline',
                shop: 'test-shop',
                token: 'shpca_'.$token,
                expires: now()->addHour()->toIso8601String(),
                scope: 'read_products',
                refreshToken: 'shprt_'.$token,
                refreshTokenExpires: now()->addDays(90)->toIso8601String(),
                user: null,
            ),
            log: new ShopifyLog(code: $code, detail: $code),
            httpLogs: [],
            response: new ResponseInfo(status: $code === 'success' ? 200 : 400, body: '', headers: []),
        );
    }

    /** @test */
    public function a_stale_model_takes_over_the_stored_token_instead_of_refreshing()
    {
        $shop = $this->expiringShop();
        $this->storeElsewhere($shop);

        $this->shopifyApp()->shouldNotReceive('refreshTokenExchangedAccessToken');

        $this->assertTrue(app(TokenRefreshService::class)->refreshAccessToken($shop));
        $this->assertSame('shpca_other', $shop->access_token);
        $this->assertSame('shprt_other', $shop->refresh_token);
        $this->assertFalse($shop->isDirty());
    }

    /** @test */
    public function a_model_holding_a_converted_non_expiring_token_takes_over_the_new_token()
    {
        $shop = $this->createShop(['access_token' => 'shpat_non_expiring']);
        $this->storeElsewhere($shop, 'converted');

        $this->shopifyApp()->shouldNotReceive('refreshTokenExchangedAccessToken');

        $this->assertTrue(app(TokenRefreshService::class)->refreshAccessToken($shop));
        $this->assertSame('shpca_converted', $shop->access_token);
    }

    /** @test */
    public function a_current_model_refreshes_and_stores_the_new_pair()
    {
        $shop = $this->expiringShop();

        $this->shopifyApp()->shouldReceive('refreshTokenExchangedAccessToken')
            ->once()
            ->with(Mockery::on(fn (array $token) => $token['refreshToken'] === 'shprt_old'))
            ->andReturn($this->refreshResult('success', 'new'));

        $this->assertTrue(app(TokenRefreshService::class)->refreshAccessToken($shop));
        $this->assertSame('shpca_new', $shop->fresh()->access_token);
        $this->assertSame('shprt_new', $shop->fresh()->refresh_token);
    }

    /** @test */
    public function a_rejected_refresh_does_not_clear_a_token_stored_in_the_meantime()
    {
        $shop = $this->expiringShop();

        // While Shopify answers invalid_grant, a token exchange stores a new pair.
        $this->shopifyApp()->shouldReceive('refreshTokenExchangedAccessToken')
            ->once()
            ->andReturnUsing(function () use ($shop) {
                $this->storeElsewhere($shop, 'exchanged');

                return $this->refreshResult('invalid_grant');
            });

        $this->assertTrue(app(TokenRefreshService::class)->refreshAccessToken($shop));
        $this->assertSame('shpca_exchanged', $shop->fresh()->access_token);
        $this->assertSame('shpca_exchanged', $shop->access_token);
    }

    /** @test */
    public function a_rejected_refresh_still_clears_the_rejected_tokens()
    {
        $shop = $this->expiringShop();

        $this->shopifyApp()->shouldReceive('refreshTokenExchangedAccessToken')
            ->once()
            ->andReturn($this->refreshResult('invalid_grant'));

        $this->assertFalse(app(TokenRefreshService::class)->refreshAccessToken($shop));
        $this->assertNull($shop->fresh()->access_token);
        $this->assertNull($shop->fresh()->refresh_token);
        $this->assertNull($shop->access_token);
    }

    /** @test */
    public function it_waits_for_a_running_refresh_and_uses_its_token()
    {
        config(['shopify.token_refresh.lock_wait_seconds' => 1]);
        $shop = $this->expiringShop();

        // Another process holds the lock and has already stored its new pair.
        $lock = Cache::lock('shopify:token-refresh:'.$shop->getKey(), 30);
        $this->assertTrue($lock->get());
        $this->storeElsewhere($shop);

        $this->shopifyApp()->shouldNotReceive('refreshTokenExchangedAccessToken');

        $this->assertTrue(app(TokenRefreshService::class)->refreshAccessToken($shop));
        $this->assertSame('shpca_other', $shop->access_token);

        $lock->release();
    }

    /** @test */
    public function it_gives_up_when_the_lock_stays_taken_and_nothing_changed()
    {
        config(['shopify.token_refresh.lock_wait_seconds' => 1]);
        $shop = $this->expiringShop();

        $lock = Cache::lock('shopify:token-refresh:'.$shop->getKey(), 30);
        $this->assertTrue($lock->get());

        $this->shopifyApp()->shouldNotReceive('refreshTokenExchangedAccessToken');

        $this->assertFalse(app(TokenRefreshService::class)->refreshAccessToken($shop));
        $this->assertSame('shpca_old', $shop->fresh()->access_token);

        $lock->release();
    }

    /** @test */
    public function the_lock_is_released_after_a_refresh()
    {
        $shop = $this->expiringShop();

        $this->shopifyApp()->shouldReceive('refreshTokenExchangedAccessToken')
            ->once()
            ->andReturn($this->refreshResult('success', 'new'));

        app(TokenRefreshService::class)->refreshAccessToken($shop);

        $this->assertTrue(Cache::lock('shopify:token-refresh:'.$shop->getKey(), 30)->get());
    }

    /**
     * Point the lock at a cache store that fails: 'lock' throws when the lock is
     * requested (cache down), 'release' throws only when it is released.
     */
    private function useBrokenLockStore(string $failOn): void
    {
        Cache::extend('broken-locks', fn () => Cache::repository(new class($failOn) extends ArrayStore
        {
            public function __construct(private string $failOn)
            {
                parent::__construct();
            }

            public function lock($name, $seconds = 0, $owner = null)
            {
                if ($this->failOn === 'lock') {
                    throw new RuntimeException('Connection refused');
                }

                return new class($this, $name, $seconds, $owner) extends ArrayLock
                {
                    public function release()
                    {
                        throw new RuntimeException('Connection lost');
                    }
                };
            }
        }));

        config([
            'cache.stores.broken-locks' => ['driver' => 'broken-locks'],
            'shopify.token_refresh.lock_store' => 'broken-locks',
        ]);
    }

    /** @test */
    public function it_refreshes_without_the_lock_when_the_lock_store_is_unavailable()
    {
        $this->useBrokenLockStore('lock');
        $shop = $this->expiringShop();

        $this->shopifyApp()->shouldReceive('refreshTokenExchangedAccessToken')
            ->once()
            ->andReturn($this->refreshResult('success', 'new'));

        $this->assertTrue(app(TokenRefreshService::class)->refreshAccessToken($shop));
        $this->assertSame('shpca_new', $shop->fresh()->access_token);
    }

    /** @test */
    public function without_the_lock_a_stale_model_still_takes_over_the_stored_token()
    {
        $this->useBrokenLockStore('lock');
        $shop = $this->expiringShop();
        $this->storeElsewhere($shop);

        $this->shopifyApp()->shouldNotReceive('refreshTokenExchangedAccessToken');

        $this->assertTrue(app(TokenRefreshService::class)->refreshAccessToken($shop));
        $this->assertSame('shpca_other', $shop->access_token);
    }

    /** @test */
    public function a_failing_lock_release_does_not_fail_the_refresh()
    {
        $this->useBrokenLockStore('release');
        $shop = $this->expiringShop();

        $this->shopifyApp()->shouldReceive('refreshTokenExchangedAccessToken')
            ->once()
            ->andReturn($this->refreshResult('success', 'new'));

        $this->assertTrue(app(TokenRefreshService::class)->refreshAccessToken($shop));
        $this->assertSame('shpca_new', $shop->fresh()->access_token);
    }

    /** @test */
    public function the_client_retries_a_401_with_the_stored_token_without_refreshing()
    {
        $shop = $this->createShop(['access_token' => 'shpat_non_expiring']);
        $stale = Shop::find($shop->getKey()); // a job that loaded the shop earlier
        $this->storeElsewhere($shop, 'converted');

        $app = $this->shopifyApp();
        $app->shouldNotReceive('refreshTokenExchangedAccessToken');
        $app->shouldReceive('adminGraphQLRequest')
            ->twice()
            ->andReturnUsing(fn (string $query, string $shopName, string $accessToken) => $accessToken === 'shpca_converted'
                ? new GQLResult(true, $shop->domain, ['shop' => ['name' => 'Test Shop']], null, new ShopifyLog('ok', 'ok'), [], new ResponseInfo(200, '', []))
                : new GQLResult(false, null, null, null, new ShopifyLog('unauthorized', 'Invalid API key or access token'), [], new ResponseInfo(401, '', [])));

        $result = (new Client($stale))->query(new class implements Query
        {
            public function query(): string
            {
                return 'query { shop { name } }';
            }

            public function variables(): array
            {
                return [];
            }

            public function mapFromResponse(GQLResult $response): mixed
            {
                return $response->data['shop'];
            }
        });

        $this->assertSame(['name' => 'Test Shop'], $result);
        $this->assertSame('shpca_converted', $stale->access_token);
    }
}
