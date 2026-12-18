<?php

namespace App\Domain\Vault\Store\Dropbox;

use App\Domain\Vault\Store\OAuth\OAuthTokenManager;
use App\Models\TenantVaultStore;
use App\Models\Workspace;
use Closure;

/**
 * Builds the VaultStore of a `dropbox` store record for one workspace prefix
 * (#527). Bound as a scoped singleton, so store views and their read memo
 * live for one request.
 */
class DropboxStoreFactory
{
    /** @var array<string, DropboxVaultStore> */
    private array $stores = [];

    /** @var (Closure(int): void)|null */
    private ?Closure $sleep = null;

    public function __construct(private readonly OAuthTokenManager $tokens) {}

    public function store(TenantVaultStore $record, Workspace $workspace, string $prefix): DropboxVaultStore
    {
        $prefix = trim($prefix, '/');
        $key = ($record->id ?? 'new:'.spl_object_id($record)).'|'.($workspace->id ?? 'new:'.spl_object_id($workspace)).'|'.$prefix;

        return $this->stores[$key] ??= new DropboxVaultStore(
            new DropboxClient($record, $this->tokens, $this->sleep),
            $prefix,
            $workspace,
            $record,
        );
    }

    /** Drops the store views and their read memo (tests simulating a new request). */
    public function forgetStores(): void
    {
        $this->stores = [];
    }

    /** Tests replace the rate-limit back-off sleep. */
    public function useSleep(?Closure $sleep): void
    {
        $this->sleep = $sleep;
        $this->stores = [];
    }
}
