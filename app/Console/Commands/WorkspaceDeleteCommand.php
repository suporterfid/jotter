<?php

namespace App\Console\Commands;

use App\Domain\Provisioning\WorkspaceDeletion;
use App\Models\Workspace;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Deletes one workspace from Jotter (and with --with-store its vault store),
 * leaving the store's files where they are: a GitHub repository, S3 prefix or
 * Dropbox folder is never emptied. See WorkspaceDeletion for what goes.
 */
final class WorkspaceDeleteCommand extends Command
{
    protected $signature = 'workspace:delete
        {workspace : Workspace id, or slug with --tenant when slugs repeat across tenants}
        {--tenant= : Tenant id, to pick a workspace by slug}
        {--with-store : Also delete the vault store when no other workspace uses it (its files stay)}
        {--dry-run : Show what would be deleted and change nothing}
        {--force : Do not ask for confirmation}
        {--json : Emit JSON}';

    protected $description = 'Delete a workspace from Jotter, and optionally its vault store, without touching the files in the store.';

    public function handle(WorkspaceDeletion $deletion): int
    {
        $workspace = $this->resolveWorkspace();
        if ($workspace === null) {
            return self::FAILURE;
        }

        $withStore = (bool) $this->option('with-store');
        $plan = $deletion->plan($workspace, $withStore);

        if ($this->option('dry-run')) {
            $this->option('json')
                ? $this->rawLine((string) json_encode(['dry_run' => true] + $plan, JSON_UNESCAPED_SLASHES))
                : $this->printPlan($plan);

            return $plan['refused'] === null ? self::SUCCESS : self::FAILURE;
        }

        if ($plan['refused'] !== null) {
            $this->error($plan['refused']);

            return self::FAILURE;
        }

        if (! $this->option('force')) {
            $this->printPlan($plan);
            if (! $this->confirm(sprintf('Delete workspace %s from Jotter for good?', $workspace->slug), false)) {
                $this->comment('Nothing was changed.');

                return self::FAILURE;
            }
        }

        try {
            $counts = $deletion->delete($workspace, $withStore, 'cli:workspace:delete');
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->rawLine((string) json_encode($counts, JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'Deleted workspace %s: %d note(s), %d membership(s), %d audit row(s); %d access record(s) kept for the Marco Civil window.',
            $counts['workspace'], $counts['notes'], $counts['memberships'], $counts['audit_deleted'], $counts['access_records_kept'],
        ));
        $this->line($counts['local_folder_removed'] ? '  Local vault folder removed.' : '  No local vault folder inside the vault base path to remove.');
        if ($counts['store_deleted'] !== null) {
            $this->line(sprintf('  Vault store %d deleted; the files in it were not touched.', $counts['store_deleted']));
        } elseif ($plan['store'] !== null) {
            $this->line(sprintf('  Vault store %d kept%s; the files in it were not touched.', $plan['store']['id'], $plan['store']['reason'] ? ' ('.$plan['store']['reason'].')' : ''));
        }

        return self::SUCCESS;
    }

    private function resolveWorkspace(): ?Workspace
    {
        $key = (string) $this->argument('workspace');
        $query = Workspace::query();
        if ($this->option('tenant') !== null) {
            $query->where('tenant_id', (int) $this->option('tenant'));
        }
        $matches = ctype_digit($key) && $this->option('tenant') === null
            ? $query->whereKey((int) $key)->get()
            : $query->where(fn ($q) => $q->where('slug', $key)->when(ctype_digit($key), fn ($q) => $q->orWhere('id', (int) $key)))->get();

        if ($matches->count() === 1) {
            return $matches->first();
        }

        $this->error($matches->isEmpty()
            ? sprintf('Workspace [%s] was not found.', $key)
            : sprintf('More than one workspace is called [%s]; pass its id, or --tenant.', $key));

        return null;
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    private function printPlan(array $plan): void
    {
        $this->line(sprintf('Workspace %s (tenant %d): %d note(s) and their history, comments and memberships.', $plan['workspace'], $plan['tenant_id'], $plan['notes']));
        $this->line(sprintf('  Local vault folder %s: %s.', $plan['vault_path'], $plan['local_folder_removable'] ? 'removed' : 'kept (outside the vault base path or missing)'));
        if ($plan['store'] !== null) {
            $store = $plan['store'];
            $this->line(sprintf('  Vault store %d (%s, %s): %s. Its files are not touched.', $store['id'], $store['driver'], $store['name'],
                $store['deleted'] ? 'deleted' : 'kept'.($store['reason'] ? ' ('.$store['reason'].')' : ' (pass --with-store to delete it)')));
        }
        if ($plan['refused'] !== null) {
            $this->warn('  Refused: '.$plan['refused']);
        }
    }
}
