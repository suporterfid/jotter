<?php

namespace App\Domain\Provisioning;

use App\Domain\Audit\AuditEvent;
use App\Domain\Audit\AuditRecorder;
use App\Domain\Export\WorkspaceJsonBackup;
use App\Domain\Plan\TenantPlan;
use App\Models\Membership;
use App\Models\Note;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Workspace;
use App\Domain\Vault\Store\VaultStoreResolver;
use ZipArchive;

/**
 * Full, portable copy of one tenant (LGPD data portability): every workspace
 * vault file (notes, attachments, templates), the JSON backup the API also
 * produces, and a manifest of tenant, plan, workspaces, memberships, and users.
 */
final class TenantExporter
{
    public function __construct(
        private readonly WorkspaceJsonBackup $jsonBackup,
        private readonly TenantPlan $tenantPlan,
        private readonly AuditRecorder $auditRecorder = new AuditRecorder,
    ) {}

    /** Shortest password accepted for an encrypted export. */
    public const MIN_PASSWORD_LENGTH = 12;

    /**
     * With a password, every entry is AES-256 encrypted (WinZip AES), which
     * 7-Zip, WinRAR and Keka open; the built-in ZIP support of Windows and
     * macOS may not. Entry names stay readable: ZIP does not encrypt them.
     *
     * @return array{path: string, workspaces: int, files: int, bytes: int, encrypted: bool}
     */
    public function export(Tenant $tenant, string $zipPath, ?string $password = null): array
    {
        if ($password !== null) {
            if (! self::supportsEncryption()) {
                throw new \RuntimeException('This PHP zip extension cannot write AES-256 encrypted ZIPs (libzip without encryption support).');
            }
            if (mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
                throw new \InvalidArgumentException(sprintf('The export password must have at least %d characters.', self::MIN_PASSWORD_LENGTH));
            }
        }

        @mkdir(dirname($zipPath), 0755, true);
        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException("Unable to create export ZIP at {$zipPath}.");
        }

        $files = 0;
        $manifestWorkspaces = [];

        foreach ($tenant->workspaces()->orderBy('id')->get() as $workspace) {
            $prefix = 'workspaces/'.$workspace->slug.'/';
            $files += $this->addVault($zip, $workspace, $prefix.'vault/');

            $notes = Note::withTrashed()->where('workspace_id', $workspace->id)->orderBy('path')->get();
            $zip->addFromString($prefix.'backup.json', (string) json_encode(
                $this->jsonBackup->build($workspace, $notes),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ));
            $files++;

            $manifestWorkspaces[] = [
                'id' => $workspace->id,
                'slug' => $workspace->slug,
                'name' => $workspace->name,
                'notes' => $notes->count(),
            ];
        }

        $zip->addFromString('tenant.json', (string) json_encode($this->manifest($tenant, $manifestWorkspaces), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $files++;

        if ($password !== null) {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                if (! $zip->setEncryptionIndex($i, ZipArchive::EM_AES_256, $password)) {
                    $zip->close();
                    @unlink($zipPath);

                    throw new \RuntimeException('Unable to encrypt the export ZIP.');
                }
            }
        }

        if (! $zip->close()) {
            @unlink($zipPath);

            throw new \RuntimeException("Unable to write export ZIP at {$zipPath}.");
        }

        $this->auditRecorder->record(
            event: AuditEvent::TENANT_EXPORTED,
            tenantId: $tenant->id,
            actorId: 'cli:tenant:export',
            metadata: ['tenant_slug' => $tenant->slug, 'workspaces' => count($manifestWorkspaces), 'files' => $files, 'encrypted' => $password !== null],
        );

        return [
            'path' => $zipPath,
            'workspaces' => count($manifestWorkspaces),
            'files' => $files,
            'bytes' => (int) filesize($zipPath),
            'encrypted' => $password !== null,
        ];
    }

    public static function supportsEncryption(): bool
    {
        return defined(ZipArchive::class.'::EM_AES_256') && method_exists(ZipArchive::class, 'setEncryptionIndex');
    }

    private function addVault(ZipArchive $zip, Workspace $workspace, string $prefix): int
    {
        $store = app(VaultStoreResolver::class)->for($workspace);
        $count = 0;
        $directories = [];
        $cursor = null;

        do {
            $page = $store->list('', $cursor, 500);
            foreach ($page->entries as $entry) {
                $parent = dirname($entry->path);
                while ($parent !== '.' && $parent !== '' && ! isset($directories[$parent])) {
                    $directories[$parent] = true;
                    $zip->addEmptyDir($prefix.$parent);
                    $parent = dirname($parent);
                }

                $zip->addFromString($prefix.$entry->path, $store->read($entry->path));
                $count++;
            }
            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        return $count;
    }

    /**
     * @param  list<array<string, mixed>>  $workspaces
     * @return array<string, mixed>
     */
    private function manifest(Tenant $tenant, array $workspaces): array
    {
        $memberships = Membership::query()->where('tenant_id', $tenant->id)->orderBy('id')->get();
        $userIds = $memberships->pluck('subject_id')->filter(static fn ($id): bool => ctype_digit((string) $id))->map(static fn ($id): int => (int) $id)->unique()->all();
        $users = User::query()->whereIn('id', $userIds)->orderBy('id')->get(['id', 'name', 'email', 'locale', 'is_admin', 'is_active', 'created_at']);

        return [
            'format' => 'jotter-tenant-export',
            'version' => '1.0',
            'exported_at' => now()->toIso8601String(),
            'tenant' => [
                'id' => $tenant->id,
                'slug' => $tenant->slug,
                'name' => $tenant->name,
                'created_at' => $tenant->created_at?->toIso8601String(),
                'plan' => $this->tenantPlan->payload($tenant),
            ],
            'workspaces' => $workspaces,
            'memberships' => $memberships->map(static fn (Membership $membership): array => [
                'workspace_id' => $membership->workspace_id,
                'subject_id' => $membership->subject_id,
                'role' => $membership->role,
            ])->all(),
            'users' => $users->map(static fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'locale' => $user->locale,
                'is_admin' => (bool) $user->is_admin,
                'is_active' => (bool) $user->is_active,
                'created_at' => $user->created_at?->toIso8601String(),
            ])->all(),
        ];
    }
}
