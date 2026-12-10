<?php

namespace Esign\LaravelShopify\Auth;

use Esign\LaravelShopify\Enums\LogCategory;
use Esign\LaravelShopify\Models\Shop;
use Esign\LaravelShopify\Support\ShopifyLogger;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Shopify\App\ShopifyApp;
use Shopify\App\Types\TokenExchangeResult;
use Throwable;

/**
 * Service for refreshing expired access tokens using refresh tokens.
 *
 * Uses the official Shopify PHP library's built-in token refresh functionality.
 * Refreshes are serialised per shop with a cache lock, and a stale model takes
 * over a token another process already stored instead of refreshing again.
 */
class TokenRefreshService
{
    /** Token columns that are synced from the database into a stale model. */
    protected const TOKEN_ATTRIBUTES = [
        'access_token',
        'access_token_expires_at',
        'refresh_token',
        'refresh_token_expires_at',
        'access_token_last_refreshed_at',
    ];

    public function __construct(
        protected ShopifyApp $shopifyApp,
    ) {}

    /**
     * Refresh access token using refresh token.
     *
     * All validation happens inside the library: refresh token presence
     * (configuration_error), refresh token expiration (refresh_token_expired),
     * whether the access token is still valid (token_still_valid, with a
     * 60-second buffer) and whether it never expires at all
     * (non_expiring_no_refresh_needed). This service only reacts to the
     * result codes.
     *
     * @return bool Success/failure
     */
    public function refreshAccessToken(Shop $shop): bool
    {
        // Shopify asks to serialise refreshes per shop: a process that refreshes
        // with a refresh token another process already rotated gets invalid_grant.
        try {
            $lock = Cache::store(config('shopify.token_refresh.lock_store'))->lock(
                'shopify:token-refresh:'.$shop->getKey(),
                (int) config('shopify.token_refresh.lock_seconds', 30)
            );
            $lock->block((int) config('shopify.token_refresh.lock_wait_seconds', 15));
        } catch (LockTimeoutException) {
            ShopifyLogger::log(LogCategory::TokenLifecycle)->warning('Token refresh lock timeout, using the stored token', [
                'shop' => $shop->domain,
            ]);

            return $this->syncFromDatabase($shop) ?? false;
        } catch (Throwable $e) {
            // The lock store is unavailable (cache down, no lock support). Refresh
            // anyway rather than fail the request: the database checks in
            // refreshUsingStoredState() still keep a stale refresh from wiping a
            // newer token, so the worst case is a duplicate refresh.
            ShopifyLogger::log(LogCategory::TokenLifecycle)->warning('Token refresh lock unavailable, refreshing without lock', [
                'shop' => $shop->domain,
                'error' => $e->getMessage(),
            ]);

            return $this->refreshUsingStoredState($shop);
        }

        try {
            return $this->refreshUsingStoredState($shop);
        } finally {
            try {
                $lock->release();
            } catch (Throwable $e) {
                // The lock expires by itself after lock_seconds.
                ShopifyLogger::log(LogCategory::TokenLifecycle)->warning('Token refresh lock could not be released', [
                    'shop' => $shop->domain,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    protected function refreshUsingStoredState(Shop $shop): bool
    {
        $changed = $this->syncFromDatabase($shop);

        if ($changed !== null) {
            return $changed;
        }

        try {
            ShopifyLogger::log(LogCategory::TokenLifecycle)->info('Attempting token refresh', [
                'shop' => $shop->domain,
                'access_token_expires_at' => $shop->access_token_expires_at,
            ]);

            $result = $this->shopifyApp->refreshTokenExchangedAccessToken(
                $shop->getTokenExchangeAccessTokenArray()
            );

            return match ($result->log->code) {
                'success' => $this->storeRefreshedToken($shop, $result),
                'token_still_valid',
                'non_expiring_no_refresh_needed' => $this->logStillValid($shop),

                // The refresh token itself is expired or was rejected by
                // Shopify - clear tokens so the shop re-authenticates.
                'refresh_token_expired',
                'invalid_grant' => $this->clearUnusableTokens($shop, $result),

                // invalid_client (wrong/rotated app secret) and
                // configuration_error (missing inputs) are app-side
                // misconfiguration, NOT shop-token invalidity. Keep the tokens
                // so refresh resumes once the configuration is corrected,
                // instead of forcing every shop to re-authenticate.
                default => $this->logTransientFailure($shop, $result),
            };
        } catch (\Exception $e) {
            ShopifyLogger::log(LogCategory::TokenLifecycle)->error('Token refresh exception', [
                'shop' => $shop->domain,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return false;
        }
    }

    /**
     * Take over the stored tokens when another process replaced the access
     * token the model holds (refresh, token exchange, conversion).
     *
     * @return bool|null null when the stored token is the one the model holds
     *                   (nothing changed), otherwise whether a token is stored
     */
    protected function syncFromDatabase(Shop $shop): ?bool
    {
        $stored = $shop->newQueryWithoutScopes()->whereKey($shop->getKey())->first(self::TOKEN_ATTRIBUTES);

        if ($stored === null || $stored->access_token === $shop->access_token) {
            return null;
        }

        // Raw attributes, so casts on the app's model (e.g. encrypted) stay intact.
        $shop->setRawAttributes(array_merge($shop->getAttributes(), $stored->getAttributes()));
        $shop->syncOriginalAttributes(self::TOKEN_ATTRIBUTES);

        ShopifyLogger::log(LogCategory::TokenLifecycle)->info('Token was replaced by another process, using the stored token', [
            'shop' => $shop->domain,
        ]);

        return $shop->access_token !== null;
    }

    /**
     * Persist a freshly refreshed token (Shopify rotates the refresh token too).
     */
    protected function storeRefreshedToken(Shop $shop, TokenExchangeResult $result): bool
    {
        $shop->storeAccessToken($result->accessToken);

        ShopifyLogger::log(LogCategory::TokenLifecycle)->info('Token refresh successful', [
            'shop' => $shop->domain,
            'new_expires_at' => $result->accessToken->expires,
        ]);

        return true;
    }

    protected function logStillValid(Shop $shop): bool
    {
        ShopifyLogger::log(LogCategory::TokenLifecycle)->info('Token still valid, no refresh needed', [
            'shop' => $shop->domain,
        ]);

        return true;
    }

    protected function clearUnusableTokens(Shop $shop, TokenExchangeResult $result): bool
    {
        ShopifyLogger::log(LogCategory::TokenLifecycle)->warning('Refresh token unusable, clearing all tokens', [
            'shop' => $shop->domain,
            'error_code' => $result->log->code,
            'error_detail' => $result->log->detail,
        ]);

        // Only clear the tokens that were rejected: a token exchange (merchant
        // opening the app) may have stored a new pair in the meantime.
        $cleared = $shop->newQueryWithoutScopes()
            ->whereKey($shop->getKey())
            ->where('access_token', $shop->getRawOriginal('access_token'))
            ->update($this->emptyTokens());

        if ($cleared === 0) {
            return $this->syncFromDatabase($shop) ?? false;
        }

        ShopifyLogger::log(LogCategory::TokenLifecycle)->info('Clearing tokens', ['shop' => $shop->domain]);

        $shop->forceFill($this->emptyTokens())->syncOriginalAttributes(array_keys($this->emptyTokens()));

        return false;
    }

    protected function logTransientFailure(Shop $shop, TokenExchangeResult $result): bool
    {
        ShopifyLogger::log(LogCategory::TokenLifecycle)->error('Token refresh failed', [
            'shop' => $shop->domain,
            'error_code' => $result->log->code,
            'error_detail' => $result->log->detail,
        ]);

        return false;
    }

    /**
     * Clear expired/invalid tokens from shop.
     *
     * Called when refresh token is expired or invalid.
     * Shop will need to re-authenticate on next request.
     */
    public function clearTokens(Shop $shop): void
    {
        ShopifyLogger::log(LogCategory::TokenLifecycle)->info('Clearing tokens', ['shop' => $shop->domain]);

        $shop->update($this->emptyTokens());
    }

    /**
     * @return array<string, null>
     */
    protected function emptyTokens(): array
    {
        return [
            'access_token' => null,
            'access_token_expires_at' => null,
            'refresh_token' => null,
            'refresh_token_expires_at' => null,
        ];
    }
}
