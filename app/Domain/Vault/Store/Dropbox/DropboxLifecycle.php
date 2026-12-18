<?php

namespace App\Domain\Vault\Store\Dropbox;

use App\Domain\Audit\AuditEvent;
use App\Domain\Audit\AuditRecorder;
use App\Domain\Vault\Store\OAuth\OAuthConnector;
use App\Domain\Vault\Store\OAuth\OAuthProviders;
use App\Models\Tenant;
use App\Models\TenantVaultStore;
use App\Models\VaultRemoteCursor;
use App\Models\VaultRemoteFile;

/**
 * LGPD lifecycle of Dropbox stores (#529, plan §5.6, decision O8).
 *
 * The files live in the customer's own Dropbox account, and the customer is
 * the controller of that copy (as with GitHub). Deleting the organization
 * revokes Jotter's token and forgets the index; Jotter never deletes the
 * customer's files. The operator is told where they are.
 */
class DropboxLifecycle
{
    public function __construct(private readonly AuditRecorder $audit = new AuditRecorder) {}

    /**
     * @return list<array{repository: string, status: string}>
     */
    public function erase(Tenant $tenant, ?string $actorId = null): array
    {
        $results = [];
        $provider = app(OAuthProviders::class)->forDriver(DropboxOAuthProvider::NAME);
        foreach ($this->storesOf($tenant) as $record) {
            $location = $this->location($record);
            try {
                if ($provider !== null && $record->status !== TenantVaultStore::STATUS_REAUTH_REQUIRED) {
                    app(OAuthConnector::class)->disconnect($provider, $record, $actorId);
                }
                VaultRemoteFile::query()->where('vault_store_id', $record->id)->delete();
                VaultRemoteCursor::query()->where('vault_store_id', $record->id)->delete();
                $status = 'token revoked; files kept in the customer\'s Dropbox';
            } catch (\Throwable $exception) {
                $status = 'failed: '.mb_substr($exception->getMessage(), 0, 300);
            }

            // Detached from the tenant: the tenant's own audit rows go with it, this one stays.
            $this->audit->record(AuditEvent::VAULT_REMOTE_ERASED, null, null, $actorId, [
                'tenant' => (string) $tenant->slug,
                'vault_store_id' => $record->id,
                'repository' => $location,
                'status' => $status,
                'guidance' => "The notes stay in {$location}; the customer can delete that folder.",
            ]);
            $results[] = ['repository' => $location, 'status' => $status];
        }

        return $results;
    }

    /**
     * @return list<string>
     */
    public function locationsOf(Tenant $tenant): array
    {
        return $this->storesOf($tenant)->map(fn (TenantVaultStore $record): string => $this->location($record))->values()->all();
    }

    /** After `jotter:restore`: the index and cursors are older than Dropbox; the next pull reloads them. */
    public function afterRestore(): void
    {
        VaultRemoteCursor::query()->delete();
        VaultRemoteFile::query()->whereIn('vault_store_id', TenantVaultStore::query()->where('driver', DropboxOAuthProvider::NAME)->select('id'))->delete();
    }

    private function storesOf(Tenant $tenant)
    {
        return TenantVaultStore::query()->where('tenant_id', $tenant->id)->where('driver', DropboxOAuthProvider::NAME)->orderBy('id')->get();
    }

    private function location(TenantVaultStore $record): string
    {
        $account = (string) ($record->settings['account_email'] ?? $record->settings['account_name'] ?? $record->settings['account_id'] ?? '?');

        return "Dropbox app folder of {$account}";
    }
}
