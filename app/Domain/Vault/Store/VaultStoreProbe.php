<?php

namespace App\Domain\Vault\Store;

use App\Models\TenantVaultStore;
use App\Models\Workspace;

/**
 * "Test connection": proves the store is reachable and writable with a
 * write/read/delete round trip of a throwaway file at the store root (GitHub:
 * read-only checks, GitHubProbe), then records status, last_checked_at and
 * last_error. The error text never contains credentials.
 */
final class VaultStoreProbe
{
    public function __construct(
        private readonly VaultStoreResolver $resolver,
        private readonly EndpointGuard $endpoints = new EndpointGuard,
    ) {}

    /**
     * @return array{ok: bool, error: ?string}
     */
    public function probe(TenantVaultStore $record): array
    {
        $error = null;

        try {
            if ($record->decryptedCredentials() === null) {
                throw new StoreUnavailable('The stored credentials cannot be decrypted (APP_KEY changed). Enter them again.');
            }
            if ($record->driver === VaultStoreDrivers::S3) {
                $this->endpoints->check((string) ($record->settings['endpoint'] ?? ''));
            }

            $oauth = app(OAuth\OAuthProviders::class)->forDriver((string) $record->driver);
            if ($oauth !== null) {
                // Read-only (#526): a fresh token and the account it belongs to. Nothing is written.
                if ($record->status === TenantVaultStore::STATUS_REAUTH_REQUIRED) {
                    return ['ok' => false, 'error' => __('messages.vault_store_reauth_required')];
                }
                try {
                    $account = $oauth->account(app(OAuth\OAuthTokenManager::class)->accessToken($record));
                } catch (WorkspaceStorageReadOnly $readOnly) {
                    // The token manager already marked the store reauth_required; keep that status.
                    return ['ok' => false, 'error' => $readOnly->getMessage()];
                }
                if ($account->id !== (string) ($record->settings['account_id'] ?? '')) {
                    throw new StoreUnavailable($oauth->label().' answered for a different account than this store uses.');
                }

                return $this->finish($record, null);
            }

            if ($record->driver === VaultStoreDrivers::GITHUB) {
                // Read-only: a test commit would spend quota and dirty the history (#439).
                app(GitHub\GitHubProbe::class)->check($record);
                $record->refresh();

                return $this->finish($record, null);
            }

            $context = new Workspace(['tenant_id' => $record->tenant_id, 'slug' => 'probe', 'name' => 'probe']);
            // S3: under the configured prefix, the only place a prefix-scoped IAM policy allows.
            $prefix = $record->driver === VaultStoreDrivers::S3 ? (string) ($record->settings['prefix'] ?? '') : '';
            $store = $this->resolver->forStore($record, $context, $prefix);
            $path = '.jotter-probe-'.bin2hex(random_bytes(6)).'.txt';
            $payload = 'jotter probe '.now()->toIso8601String();

            $store->write($path, $payload);
            try {
                if ($store->read($path) !== $payload) {
                    throw new StoreUnavailable('The store returned different bytes than were written.');
                }
            } finally {
                $store->delete($path);
            }

            if ($record->driver === VaultStoreDrivers::S3) {
                // Versioning and lifecycle, kept for the storage screen, backups and the doctor (#447).
                app(S3\S3BucketInspector::class)->inspect($record);
            }
        } catch (\Throwable $exception) {
            $error = mb_substr($exception->getMessage(), 0, 1000);
        }

        return $this->finish($record, $error);
    }

    /**
     * @return array{ok: bool, error: ?string}
     */
    private function finish(TenantVaultStore $record, ?string $error): array
    {
        $record->forceFill([
            'status' => $error === null ? TenantVaultStore::STATUS_OK : TenantVaultStore::STATUS_FAILED,
            'last_checked_at' => now(),
            'last_error' => $error,
        ])->save();
        if ($error === null) {
            // A store that works again lifts the read-only state of its workspace.
            \App\Models\Workspace::query()->where('vault_store_id', $record->id)->where('storage_state', 'degraded')->update(['storage_state' => 'active']);
        }

        return ['ok' => $error === null, 'error' => $error];
    }
}
