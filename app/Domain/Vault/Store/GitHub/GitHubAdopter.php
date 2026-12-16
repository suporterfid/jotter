<?php

namespace App\Domain\Vault\Store\GitHub;

use App\Domain\Audit\AuditEvent;
use App\Domain\Audit\AuditRecorder;
use App\Domain\Vault\PathTraversalRejected;
use App\Domain\Vault\Store\VaultStoreDrivers;
use App\Domain\Vault\Store\VaultStoreProbe;
use App\Domain\Vault\VaultRootGuard;
use App\Models\Tenant;
use App\Models\TenantVaultStore;
use App\Models\VaultSyncState;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Adopts existing GitHub repositories as workspaces (#474). *Move a workspace*
 * refuses a non-empty destination, so a brain that already lives in a
 * repository needs this path instead: one GitHub vault store and one workspace
 * per repository, bound together, then `vault:pull --pending` imports the
 * whole tree on the next scheduler tick (the first pull with an empty manifest
 * projects every file). Nothing is written to the repository.
 */
final class GitHubAdopter
{
    public const CREATED = 'created';

    public const SKIPPED = 'skipped';

    public const FAILED = 'failed';

    public function __construct(
        private readonly GitHubAppAuth $app,
        private readonly VaultStoreProbe $probe,
        private readonly VaultRootGuard $rootGuard,
        private readonly AuditRecorder $audit,
    ) {}

    /**
     * Default workspace slug for a repository: its name without a trailing
     * "-brain" (dev-vps-brain -> dev-vps), lowercased.
     */
    public static function defaultSlug(string $repo): string
    {
        $slug = Str::slug(preg_replace('/-brain$/i', '', $repo) ?: $repo);

        return $slug === '' ? Str::slug($repo) : $slug;
    }

    /**
     * @param list<array{full_name: string, branch?: ?string, slug?: ?string, name?: ?string}> $requested
     * @return list<array{full_name: string, status: string, reason: ?string, vault_store_id: ?int, workspace_id: ?int, slug: ?string}>
     *
     * @throws GitHubApiError when the installation's repositories cannot be listed
     */
    public function adopt(Tenant $tenant, int $installationId, array $requested, ?string $actorId): array
    {
        $listing = $this->app->installationRepositories($installationId);
        $available = [];
        foreach ($listing['repositories'] as $repository) {
            $available[strtolower($repository['full_name'])] = $repository;
        }

        $results = [];
        foreach ($requested as $row) {
            $fullName = trim((string) ($row['full_name'] ?? ''));
            $repository = $available[strtolower($fullName)] ?? null;
            if ($repository === null) {
                $results[] = $this->result($fullName, self::FAILED, 'not_in_installation');

                continue;
            }

            $results[] = $this->adoptOne(
                $tenant,
                $installationId,
                $repository,
                trim((string) ($row['branch'] ?? '')) ?: $repository['default_branch'],
                trim((string) ($row['slug'] ?? '')) ?: self::defaultSlug($repository['repo']),
                trim((string) ($row['name'] ?? '')) ?: $repository['repo'],
                $actorId,
            );
        }

        return $results;
    }

    /**
     * @param array{owner: string, repo: string, full_name: string, default_branch: string} $repository
     * @return array{full_name: string, status: string, reason: ?string, vault_store_id: ?int, workspace_id: ?int, slug: ?string}
     */
    private function adoptOne(Tenant $tenant, int $installationId, array $repository, string $branch, string $slug, string $name, ?string $actorId): array
    {
        $fullName = $repository['full_name'];
        if (preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/', $slug) !== 1) {
            return $this->result($fullName, self::FAILED, 'invalid_slug', slug: $slug);
        }

        $store = $this->existingStore($repository, $branch);
        if ($store !== null && (int) $store->tenant_id !== (int) $tenant->id) {
            return $this->result($fullName, self::SKIPPED, 'repository_in_use', slug: $slug);
        }
        if ($store !== null && $store->workspaces()->exists()) {
            $workspace = $store->workspaces()->first();

            return $this->result($fullName, self::SKIPPED, 'already_adopted', $store->id, $workspace?->id, $workspace?->slug);
        }
        if (Workspace::query()->where('tenant_id', $tenant->id)->where('slug', $slug)->exists()) {
            return $this->result($fullName, self::SKIPPED, 'slug_taken', slug: $slug);
        }

        try {
            $vaultPath = $this->rootGuard->validate(rtrim((string) config('vault.base_path'), '/').'/'.$slug);
        } catch (PathTraversalRejected) {
            return $this->result($fullName, self::FAILED, 'invalid_vault_path', slug: $slug);
        }
        if (is_dir($vaultPath) && count(scandir($vaultPath) ?: []) > 2) {
            return $this->result($fullName, self::SKIPPED, 'vault_path_not_empty', slug: $slug);
        }

        $createdStore = false;
        if ($store === null) {
            $store = TenantVaultStore::create([
                'tenant_id' => $tenant->id,
                'name' => $this->uniqueStoreName($tenant, $fullName),
                'driver' => VaultStoreDrivers::GITHUB,
                'settings' => [
                    'owner' => $repository['owner'],
                    'repo' => $repository['repo'],
                    'branch' => $branch,
                    'installation_id' => $installationId,
                    'controller_confirmed' => true,
                ],
                'credentials' => null,
                'status' => TenantVaultStore::STATUS_UNTESTED,
            ]);
            $createdStore = true;
        }

        $probe = $this->probe->probe($store);
        if (! $probe['ok']) {
            $reason = mb_substr((string) ($store->fresh()?->last_error ?? 'probe_failed'), 0, 300);
            if ($createdStore) {
                $store->delete();
            }

            return $this->result($fullName, self::FAILED, $reason, $createdStore ? null : $store->id, slug: $slug);
        }

        if (! is_dir($vaultPath)) {
            @mkdir($vaultPath, 0755, true);
        }

        $workspace = DB::transaction(function () use ($tenant, $slug, $name, $vaultPath, $store): Workspace {
            $workspace = Workspace::create(['tenant_id' => $tenant->id, 'slug' => $slug, 'name' => $name, 'vault_path' => $vaultPath]);
            $workspace->forceFill(['vault_store_id' => $store->id, 'vault_prefix' => ''])->save();
            VaultSyncState::query()->updateOrCreate(['vault_store_id' => $store->id], ['pull_pending' => true]);

            return $workspace;
        });

        $this->audit->record(AuditEvent::VAULT_STORE_GITHUB_ADOPTED, $tenant->id, $workspace->id, $actorId, [
            'vault_store_id' => $store->id,
            'repository' => $fullName,
            'branch' => $branch,
            'installation_id' => $installationId,
        ]);

        return $this->result($fullName, self::CREATED, null, $store->id, $workspace->id, $workspace->slug);
    }

    /**
     * @param array{owner: string, repo: string} $repository
     */
    private function existingStore(array $repository, string $branch): ?TenantVaultStore
    {
        $fullName = strtolower($repository['owner'].'/'.$repository['repo']);

        return TenantVaultStore::query()->where('driver', VaultStoreDrivers::GITHUB)->get()
            ->first(fn (TenantVaultStore $store): bool => strtolower(($store->settings['owner'] ?? '').'/'.($store->settings['repo'] ?? '')) === $fullName
                && (string) ($store->settings['branch'] ?? 'main') === $branch);
    }

    private function uniqueStoreName(Tenant $tenant, string $fullName): string
    {
        $name = $fullName;
        for ($i = 2; TenantVaultStore::query()->where('tenant_id', $tenant->id)->where('name', $name)->exists(); $i++) {
            $name = $fullName.' ('.$i.')';
        }

        return $name;
    }

    /**
     * @return array{full_name: string, status: string, reason: ?string, vault_store_id: ?int, workspace_id: ?int, slug: ?string}
     */
    private function result(string $fullName, string $status, ?string $reason, ?int $storeId = null, ?int $workspaceId = null, ?string $slug = null): array
    {
        return ['full_name' => $fullName, 'status' => $status, 'reason' => $reason, 'vault_store_id' => $storeId, 'workspace_id' => $workspaceId, 'slug' => $slug];
    }
}
