<?php

namespace App\Domain\Vault\Store\OAuth;

use App\Domain\Audit\AuditEvent;
use App\Domain\Audit\AuditRecorder;
use App\Domain\Vault\Store\StoreUnavailable;
use App\Domain\Vault\Store\WorkspaceStorageReadOnly;
use App\Models\TenantVaultStore;
use App\Models\Workspace;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/**
 * Access tokens for OAuth stores (plan §4.3). Only the refresh token is
 * durable (`vault_stores.credentials.refresh_token`, encrypted); the access
 * token lives in the cache, encrypted, until 5 minutes before it expires.
 *
 * Renewal runs under a per-store lock: Microsoft rotates refresh tokens, so
 * two cron processes refreshing at once would leave the store with a token
 * the provider already replaced. Inside the lock the cache and the store are
 * read again, so the second process reuses the first one's token.
 *
 * A revoked grant turns the store `reauth_required`: its workspaces become
 * read-only (423) until an admin reconnects.
 */
class OAuthTokenManager
{
    private const EARLY_SECONDS = 300;

    private const LOCK_SECONDS = 30;

    private const WAIT_SECONDS = 10;

    public function __construct(
        private readonly OAuthProviders $providers,
        private readonly OAuthAppCredentials $apps,
    ) {}

    /**
     * @throws WorkspaceStorageReadOnly when the store needs Reconnect
     * @throws StoreUnavailable when the provider or the app is unavailable
     */
    public function accessToken(TenantVaultStore $store): string
    {
        $cached = $this->cached($store);
        if ($cached !== null) {
            return $cached;
        }

        try {
            return Cache::lock(self::lockKey($store), self::LOCK_SECONDS)->block(self::WAIT_SECONDS, function () use ($store): string {
                $cached = $this->cached($store);
                if ($cached !== null) {
                    return $cached;
                }

                return $this->refresh($store->fresh() ?? $store);
            });
        } catch (LockTimeoutException) {
            throw new StoreUnavailable('Token refresh for vault store #'.$store->id.' is taking too long.');
        }
    }

    /** Keep a token the connect flow just obtained, so the first call needs no refresh. */
    public function remember(TenantVaultStore $store, OAuthTokens $tokens): void
    {
        $ttl = $tokens->expiresIn - self::EARLY_SECONDS;
        if ($ttl > 0) {
            Cache::put(self::cacheKey($store), Crypt::encryptString($tokens->accessToken), $ttl);
        }
    }

    public function forget(TenantVaultStore $store): void
    {
        Cache::forget(self::cacheKey($store));
    }

    /** The store keeps its settings and workspaces; only an admin's Reconnect brings it back. */
    public function markReauthRequired(TenantVaultStore $store, string $reason): void
    {
        $store->refresh();
        $already = $store->status === TenantVaultStore::STATUS_REAUTH_REQUIRED;
        $store->forceFill([
            'status' => TenantVaultStore::STATUS_REAUTH_REQUIRED,
            'last_error' => mb_substr($reason, 0, 1000),
            'last_checked_at' => now(),
        ])->save();
        $this->forget($store);
        Workspace::query()->where('vault_store_id', $store->id)->where('storage_state', 'active')->update(['storage_state' => 'degraded']);

        if (! $already) {
            (new AuditRecorder)->record(AuditEvent::VAULT_STORE_REAUTH_REQUIRED, (int) $store->tenant_id, null, null, [
                'vault_store_id' => $store->id,
                'driver' => $store->driver,
                'error' => mb_substr($reason, 0, 500),
            ]);
        }
    }

    private function refresh(TenantVaultStore $store): string
    {
        if ($store->status === TenantVaultStore::STATUS_REAUTH_REQUIRED) {
            throw $this->readOnly($store);
        }
        $provider = $this->providers->forDriver((string) $store->driver);
        $client = $provider === null ? null : $this->apps->for($provider->name());
        if ($provider === null || $client === null) {
            throw new StoreUnavailable('No OAuth app is configured for the '.$store->driver.' driver.');
        }

        $credentials = $store->decryptedCredentials();
        $refreshToken = is_array($credentials) ? (string) ($credentials['refresh_token'] ?? '') : '';
        if ($refreshToken === '') {
            $this->markReauthRequired($store, $credentials === null ? 'The stored token cannot be decrypted (APP_KEY changed).' : 'No refresh token is stored.');
            throw $this->readOnly($store);
        }

        try {
            $tokens = $provider->refresh($client, $refreshToken);
        } catch (OAuthError $error) {
            if ($error->grantRevoked) {
                $this->markReauthRequired($store, $provider->label().' refused the stored authorization ('.$error->getMessage().').');
                throw $this->readOnly($store);
            }
            throw new StoreUnavailable($provider->label().' token refresh failed: '.$error->getMessage());
        }

        if ($tokens->refreshToken !== null && $tokens->refreshToken !== '' && $tokens->refreshToken !== $refreshToken) {
            $store->credentials = array_merge($credentials ?? [], ['refresh_token' => $tokens->refreshToken]);
            $store->save();
        }
        $this->remember($store, $tokens);

        return $tokens->accessToken;
    }

    private function cached(TenantVaultStore $store): ?string
    {
        $value = Cache::get(self::cacheKey($store));
        if (! is_string($value)) {
            return null;
        }
        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
            return null;
        }
    }

    private function readOnly(TenantVaultStore $store): WorkspaceStorageReadOnly
    {
        return new WorkspaceStorageReadOnly((int) $store->id, '', 'messages.vault_store_reauth_required');
    }

    private static function cacheKey(TenantVaultStore $store): string
    {
        return 'oauth-vault-token:'.$store->id;
    }

    private static function lockKey(TenantVaultStore $store): string
    {
        return 'oauth-vault-refresh:'.$store->id;
    }
}
