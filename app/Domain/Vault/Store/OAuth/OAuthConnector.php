<?php

namespace App\Domain\Vault\Store\OAuth;

use App\Domain\Audit\AuditEvent;
use App\Domain\Audit\AuditRecorder;
use App\Models\Tenant;
use App\Models\TenantVaultStore;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Connect, Reconnect and Disconnect for OAuth stores (plan §4.2).
 *
 * begin(): a single-use `state` (only its hash is stored; 10 minutes; bound to
 * the tenant, the admin and, for Reconnect, the store) and a PKCE S256
 * verifier (stored encrypted), always, even with a client secret.
 *
 * complete(): consumes the state before anything else, exchanges the code,
 * reads the account (a read-only probe: nothing is written to the drive) and
 * creates the store, or updates the store of that same account (O5: one
 * store per connected account). Reconnect must come back with the account the
 * store already uses, so its workspaces never silently point at another drive.
 */
class OAuthConnector
{
    public const STATE_MINUTES = 10;

    public function __construct(
        private readonly OAuthAppCredentials $apps,
        private readonly OAuthTokenManager $tokens,
        private readonly AuditRecorder $audit = new AuditRecorder,
    ) {}

    /** @return string the provider's authorization URL */
    public function begin(OAuthProvider $provider, Tenant $tenant, ?string $actorId, ?TenantVaultStore $reconnect = null): string
    {
        $client = $this->client($provider);
        $nonce = Str::random(48);
        $verifier = Str::random(64);

        DB::table('oauth_connect_states')->insert([
            'nonce_hash' => hash('sha256', $nonce),
            'provider' => $provider->name(),
            'tenant_id' => $tenant->id,
            'actor_id' => $actorId,
            'vault_store_id' => $reconnect?->id,
            'code_verifier' => encrypt($verifier),
            'expires_at' => now()->addMinutes(self::STATE_MINUTES),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $provider->authorizeUrl($client, OAuthAppCredentials::redirectUri($provider->name()), $nonce, self::challenge($verifier));
    }

    /**
     * @throws OAuthConnectRefused
     * @throws OAuthError
     */
    public function complete(OAuthProvider $provider, string $state, string $code, ?string $actorId, bool $bypassActorCheck = false): TenantVaultStore
    {
        $row = $state === '' ? null : DB::table('oauth_connect_states')
            ->where('nonce_hash', hash('sha256', $state))->where('provider', $provider->name())->first();
        if ($row === null || $row->used_at !== null || now()->greaterThan($row->expires_at)) {
            throw new OAuthConnectRefused('state_invalid');
        }
        // Single use, even when what follows fails.
        if (DB::table('oauth_connect_states')->where('id', $row->id)->whereNull('used_at')->update(['used_at' => now()]) === 0) {
            throw new OAuthConnectRefused('state_invalid');
        }
        if (! $bypassActorCheck && $row->actor_id !== null && $row->actor_id !== $actorId) {
            throw new OAuthConnectRefused('state_invalid');
        }
        if ($code === '') {
            throw new OAuthConnectRefused('denied', (int) $row->tenant_id);
        }

        $tenant = Tenant::query()->findOrFail($row->tenant_id);
        $client = $this->client($provider);
        $tokens = $provider->exchangeCode($client, OAuthAppCredentials::redirectUri($provider->name()), $code, (string) decrypt($row->code_verifier));
        if ($tokens->refreshToken === null || $tokens->refreshToken === '') {
            throw new OAuthConnectRefused('no_refresh_token', (int) $tenant->id);
        }
        $account = $provider->account($tokens->accessToken);

        $store = $row->vault_store_id === null ? $this->storeOfAccount($provider, $tenant, $account) : TenantVaultStore::query()
            ->where('tenant_id', $tenant->id)->where('driver', $provider->driver())->find($row->vault_store_id);
        if ($row->vault_store_id !== null && $store === null) {
            throw new OAuthConnectRefused('store_gone', (int) $tenant->id);
        }
        if ($row->vault_store_id !== null && (string) ($store->settings['account_id'] ?? '') !== $account->id) {
            $provider->revoke($client, $tokens->accessToken);
            throw new OAuthConnectRefused('other_account', (int) $tenant->id);
        }

        $reconnected = $store !== null;
        $store = DB::transaction(function () use ($store, $provider, $tenant, $account, $tokens): TenantVaultStore {
            $store ??= new TenantVaultStore([
                'tenant_id' => $tenant->id,
                'name' => $this->uniqueName($tenant, $provider->label().' — '.($account->name !== '' ? $account->name : $account->id)),
                'driver' => $provider->driver(),
            ]);
            $store->settings = array_merge($store->settings ?? [], $provider->storeSettings($account));
            $store->credentials = array_merge($store->decryptedCredentials() ?? [], ['refresh_token' => $tokens->refreshToken]);
            $store->forceFill(['status' => TenantVaultStore::STATUS_OK, 'last_error' => null, 'last_checked_at' => now()])->save();

            return $store;
        });
        Workspace::query()->where('vault_store_id', $store->id)->where('storage_state', 'degraded')->update(['storage_state' => 'active']);
        $this->tokens->forget($store);
        $this->tokens->remember($store, $tokens);

        $this->audit->record($reconnected ? AuditEvent::VAULT_STORE_OAUTH_RECONNECTED : AuditEvent::VAULT_STORE_OAUTH_CONNECTED, (int) $tenant->id, null, $actorId, [
            'vault_store_id' => $store->id,
            'provider' => $provider->name(),
            'account_id' => $account->id,
        ]);

        return $store;
    }

    /**
     * Revokes the token at the provider (best effort) and forgets it. The
     * files stay in the customer's account (O8); the store stays until an
     * admin deletes it, so its workspaces can still be moved back.
     */
    public function disconnect(OAuthProvider $provider, TenantVaultStore $store, ?string $actorId): void
    {
        $client = $this->apps->for($provider->name());
        if ($client !== null && $store->status !== TenantVaultStore::STATUS_REAUTH_REQUIRED) {
            try {
                $provider->revoke($client, $this->tokens->accessToken($store));
            } catch (\Throwable $error) {
                report($error);
            }
        }

        $credentials = $store->decryptedCredentials() ?? [];
        unset($credentials['refresh_token']);
        $store->credentials = $credentials === [] ? null : $credentials;
        $store->save();
        $this->tokens->markReauthRequired($store, 'Disconnected by an administrator.');
        // The files stay in the customer's account; Jotter forgets its index of them (plan §5.6).
        // A Reconnect loads it again from the provider.
        \App\Models\VaultRemoteFile::query()->where('vault_store_id', $store->id)->delete();
        \App\Models\VaultRemoteCursor::query()->where('vault_store_id', $store->id)->delete();

        $this->audit->record(AuditEvent::VAULT_STORE_OAUTH_DISCONNECTED, (int) $store->tenant_id, null, $actorId, [
            'vault_store_id' => $store->id,
            'provider' => $provider->name(),
            'account_id' => $store->settings['account_id'] ?? null,
        ]);
    }

    public static function challenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    private function client(OAuthProvider $provider): OAuthClientCredentials
    {
        $client = $this->apps->for($provider->name());
        if ($client === null) {
            throw new OAuthConnectRefused('app_not_configured');
        }

        return $client;
    }

    private function storeOfAccount(OAuthProvider $provider, Tenant $tenant, OAuthAccount $account): ?TenantVaultStore
    {
        return TenantVaultStore::query()->where('tenant_id', $tenant->id)->where('driver', $provider->driver())->get()
            ->first(fn (TenantVaultStore $store): bool => (string) ($store->settings['account_id'] ?? '') === $account->id);
    }

    private function uniqueName(Tenant $tenant, string $base): string
    {
        $base = mb_substr($base, 0, 180);
        $name = $base;
        for ($i = 2; TenantVaultStore::query()->where('tenant_id', $tenant->id)->where('name', $name)->exists(); $i++) {
            $name = $base.' ('.$i.')';
        }

        return $name;
    }
}
