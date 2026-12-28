<?php

namespace App\Domain\Health;

use App\Support\LegalTerms;
use App\Support\ReleaseVersion;
use App\Support\SchedulerHeartbeat;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\DB;

/**
 * Self-diagnosis for one shared-hosting installation. Every check is pure PHP:
 * no shelling out, no network calls beyond the configured database connection.
 */
final class InstanceDoctor
{
    public const MINIMUM_PHP_VERSION = '8.5.0';

    /**
     * First release of each branch with the PHP security fixes of 17 Dec 2026
     * (among them CVE-2026-151070 mysqlnd gb18030 escaping, CVE-2026-128988 shell
     * escaping, CVE-2026-151113 and CVE-2026-150630 in mod_php). Raise these when
     * a later security release lands.
     *
     * @var array<string, string>
     */
    public const PATCHED_PHP_RELEASES = [
        '8.2' => '8.2.37',
        '8.3' => '8.3.38',
        '8.4' => '8.4.29',
        '8.5' => '8.5.14',
        '8.6' => '8.6.1',
    ];

    /**
     * Last day of upstream security support per branch (php.net/supported-versions).
     *
     * @var array<string, string>
     */
    public const PHP_SECURITY_SUPPORT_ENDS = [
        '8.2' => '2026-12-31',
        '8.3' => '2027-12-31',
        '8.4' => '2028-12-31',
        '8.5' => '2029-12-31',
        '8.6' => '2030-12-31',
    ];

    /** The branch every Jotter environment runs and `jt ci` tests (dev, CI, release build, production). */
    public const STANDARD_PHP_BRANCH = '8.5';

    /** A branch this close to its end of security support gets a heads-up in the message. */
    public const PHP_EOL_NOTICE_DAYS = 60;

    /**
     * Connection charsets whose multibyte sequences can hide a quote from the
     * client-side escaping of emulated prepares (CVE-2026-151070 for gb18030;
     * the others are the classic escaping-unsafe sets).
     *
     * @var list<string>
     */
    public const UNSAFE_DATABASE_CHARSETS = ['gb18030', 'gbk', 'gb2312', 'big5', 'sjis', 'cp932', 'eucjpms'];

    /** A deletion request this old is half-way to the 30 days the privacy policy promises. */
    public const DELETION_REQUEST_WARN_DAYS = 15;

    /** Six months, counted generously (the longest six-month span is 184 days). */
    public const ACCESS_RECORD_DAYS = 184;

    public const SCHEDULER_MAX_AGE_MINUTES = 5;

    public const DISK_CRITICAL_BYTES = 100 * 1024 * 1024;

    public const DISK_WARNING_BYTES = 1024 * 1024 * 1024;

    /**
     * Extensions the runtime actually requires (composer.lock `ext-*` requirements
     * plus the drivers this application uses directly).
     *
     * @var list<string>
     */
    public const REQUIRED_EXTENSIONS = [
        'pdo_mysql',
        'mbstring',
        'openssl',
        'tokenizer',
        'ctype',
        'json',
        'fileinfo',
        'filter',
        'dom',
        'libxml',
        'iconv',
        'session',
        'curl',
        'zip',
    ];

    /**
     * Extensions that only degrade optional features when missing.
     *
     * @var list<string>
     */
    public const RECOMMENDED_EXTENSIONS = ['intl', 'bcmath', 'gd'];

    public function __construct(
        private readonly Migrator $migrator,
    ) {}

    public function run(): DoctorReport
    {
        $isProduction = $this->isProduction();
        $databaseCheck = $this->checkDatabase();

        $checks = [
            $this->checkPhpVersion(),
            $this->checkPhpSecurity(),
            $this->checkRequiredExtensions(),
            $this->checkRecommendedExtensions(),
            $this->checkInstanceSlug(),
            $this->checkAppEnvironment(),
            $this->checkAppKey(),
            $this->checkAppDebug($isProduction),
            $this->checkAppUrl($isProduction),
            $this->checkSessionSecurity(),
            $this->checkLogRetention(),
            $this->checkAccessLogRetention(),
            $this->checkWritable('storage_writable', 'storage/ writable', $this->storageDirectories()),
            $this->checkWritable('bootstrap_cache_writable', 'bootstrap/cache writable', [base_path('bootstrap/cache')]),
            $this->checkVaultPath(),
            $this->checkVaultOutsideDocumentRoot(),
            $this->checkVaultDiskSpace(),
            $databaseCheck,
            $this->checkDatabaseCharset(),
            $this->checkPendingMigrations($databaseCheck->passed),
            $this->checkInstalled($databaseCheck->passed),
            $this->checkMailer(),
            $this->checkMailFrom(),
            $this->checkScheduler(),
            ...$this->checkOAuth(),
            $this->checkSemantic(),
            $this->checkBackup($databaseCheck->passed),
            $this->checkBackupEncryption(),
            $this->checkErasureLog(),
            $this->checkQuotas(),
            $this->checkVaultStores($databaseCheck->passed),
            (new \App\Domain\Vault\Store\GitHub\GitHubDoctor)->check($databaseCheck->passed),
            (new \App\Domain\Vault\Store\S3\S3Doctor)->check($databaseCheck->passed),
            (new \App\Domain\Vault\Store\OAuth\OAuthDoctor)->check($databaseCheck->passed),
            $this->checkAdminTwoFactor($databaseCheck->passed),
            $this->checkDeletionRequests($databaseCheck->passed),
        ];

        return new DoctorReport(
            instance: $this->instanceSlug(),
            version: ReleaseVersion::current(),
            environment: (string) config('app.env'),
            checks: $checks,
        );
    }

    /**
     * Embedded OAuth server for MCP web clients (brain plan PR 6). Checked
     * in-process (route table and metadata controller), never with an HTTP
     * call to ourselves, which some shared hosts block.
     *
     * @return list<DoctorCheck>
     */
    private function checkOAuth(): array
    {
        if (! (bool) config('jotter.oauth.enabled', false)) {
            return [DoctorCheck::pass('oauth', 'OAuth for MCP web clients', false, 'Disabled (JOTTER_OAUTH_ENABLED=false); Claude web and ChatGPT cannot connect by URL.')];
        }

        $checks = [];
        $issuer = \App\Domain\OAuth\OAuthServer::issuer();
        $checks[] = str_starts_with($issuer, 'https://')
            ? DoctorCheck::pass('oauth_issuer', 'OAuth issuer (APP_URL)', true, $issuer, ['issuer' => $issuer, 'resource' => \App\Domain\OAuth\OAuthServer::resource()])
            : DoctorCheck::fail('oauth_issuer', 'OAuth issuer (APP_URL)', true, sprintf("APP_URL is '%s'; OAuth clients require the public https:// origin.", $issuer), ['issuer' => $issuer]);

        $missing = [];
        foreach (['/.well-known/oauth-protected-resource/api/mcp', '/.well-known/oauth-authorization-server', '/oauth/authorize'] as $path) {
            try {
                \Illuminate\Support\Facades\Route::getRoutes()->match(\Illuminate\Http\Request::create($path, 'GET'));
            } catch (\Throwable) {
                $missing[] = $path;
            }
        }
        foreach (['/oauth/register', '/oauth/token', '/oauth/revoke'] as $path) {
            try {
                \Illuminate\Support\Facades\Route::getRoutes()->match(\Illuminate\Http\Request::create($path, 'POST'));
            } catch (\Throwable) {
                $missing[] = $path;
            }
        }
        $metadata = (array) app(\App\Http\Controllers\OAuthMetadataController::class)->authorizationServer()->getData(true);
        $checks[] = $missing === [] && ($metadata['issuer'] ?? null) === $issuer
            ? DoctorCheck::pass('oauth_metadata', 'OAuth metadata and endpoints', true, 'RFC 9728/8414 metadata and the register/authorize/token/revoke routes are registered.', ['token_endpoint' => $metadata['token_endpoint'] ?? null])
            : DoctorCheck::fail('oauth_metadata', 'OAuth metadata and endpoints', true, 'Missing routes: '.implode(', ', $missing ?: ['(issuer mismatch)']).'. Clear the route cache (php artisan route:clear).', ['missing' => $missing]);

        $allowlist = (array) config('jotter.oauth.redirect_allowlist', []);
        $invalid = array_values(array_filter($allowlist, static function ($pattern): bool {
            $pattern = (string) $pattern;
            if (str_starts_with($pattern, 'https://')) {
                return false;
            }

            return preg_match('#^http://(localhost|127\.0\.0\.1|\[::1\])(:|/|$)#i', $pattern) !== 1;
        }));
        if ($allowlist === []) {
            $checks[] = DoctorCheck::fail('oauth_redirect_allowlist', 'OAuth redirect allowlist', true, 'JOTTER_OAUTH_REDIRECT_ALLOWLIST is empty; no client can register.');
        } elseif ($invalid !== []) {
            $checks[] = DoctorCheck::fail('oauth_redirect_allowlist', 'OAuth redirect allowlist', true, 'Entries must be https:// or http on loopback: '.implode(', ', $invalid), ['invalid' => $invalid]);
        } else {
            $hasClaude = in_array('https://claude.ai/api/mcp/auth_callback', $allowlist, true);
            $checks[] = DoctorCheck::pass('oauth_redirect_allowlist', 'OAuth redirect allowlist', true, sprintf('%d entr%s%s.', count($allowlist), count($allowlist) === 1 ? 'y' : 'ies', $hasClaude ? ', Claude web included' : '; Claude web callback not listed'), ['allowlist' => $allowlist]);
        }

        $scheduled = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->contains(static fn ($event): bool => str_contains((string) ($event->command ?? ''), 'oauth:prune'));
        $checks[] = $scheduled
            ? DoctorCheck::pass('oauth_prune', 'oauth:prune scheduled', false, 'Daily at 02:45.')
            : DoctorCheck::fail('oauth_prune', 'oauth:prune scheduled', false, 'oauth:prune is not in the schedule; expired OAuth codes and tokens will accumulate.');

        $checks[] = $this->checkOutboundHttps();

        return $checks;
    }

    /**
     * Client ID Metadata Documents (#411) need the server to fetch the client's
     * https URL. One short request to a public host tells whether outbound
     * HTTPS works from this hosting account; any HTTP answer counts.
     */
    private function checkOutboundHttps(): DoctorCheck
    {
        if (! \App\Domain\OAuth\ClientMetadataDocuments::enabled()) {
            return DoctorCheck::pass('oauth_cimd', 'OAuth client metadata documents', false, 'Disabled (JOTTER_OAUTH_CIMD_ENABLED=false); clients use dynamic registration.');
        }

        $probe = (string) config('jotter.oauth.cimd.probe_url', 'https://claude.ai/');
        try {
            $status = \Illuminate\Support\Facades\Http::timeout(5)->connectTimeout(3)->withOptions(['allow_redirects' => false])->head($probe)->status();
        } catch (\Throwable $exception) {
            return DoctorCheck::fail('oauth_cimd', 'OAuth client metadata documents', false, sprintf('Outbound HTTPS to %s failed (%s); clients that use metadata documents cannot connect, dynamic registration still works. Allow outbound HTTPS or set JOTTER_OAUTH_CIMD_ENABLED=false.', $probe, class_basename($exception)), ['probe_url' => $probe]);
        }

        return DoctorCheck::pass('oauth_cimd', 'OAuth client metadata documents', false, sprintf('Outbound HTTPS works (%s answered %d).', $probe, $status), ['probe_url' => $probe, 'status' => $status]);
    }

    /**
     * Semantic search (#412): off by default. When on, says which workspaces
     * send note text to the embedding provider and how far the index is.
     */
    private function checkSemantic(): DoctorCheck
    {
        if (! \App\Domain\Semantic\SemanticIndexer::enabled()) {
            return DoctorCheck::pass('semantic_search', 'Semantic search', false, 'Disabled (JOTTER_SEMANTIC_ENABLED=false); semantic_search falls back to full-text search.');
        }

        $baseUrl = (string) config('jotter.semantic.base_url', '');
        $host = (string) (parse_url($baseUrl, PHP_URL_HOST) ?? '');
        $scheme = (string) (parse_url($baseUrl, PHP_URL_SCHEME) ?? '');
        if ($host === '' || ($scheme !== 'https' && ! in_array($host, ['localhost', '127.0.0.1', '::1'], true))) {
            return DoctorCheck::fail('semantic_search', 'Semantic search', false, sprintf("JOTTER_EMBEDDINGS_URL is '%s'; use https, or http only to a provider on this machine.", $baseUrl), ['base_url' => $baseUrl]);
        }

        $workspaces = \App\Models\Workspace::query()->where('semantic_search', true)->pluck('slug')->all();
        if ($workspaces === []) {
            return DoctorCheck::fail('semantic_search', 'Semantic search', false, 'Enabled, but no workspace opted in. Run: php artisan semantic:index --workspace=<slug> --enable', ['base_url' => $baseUrl]);
        }

        $chunks = \App\Models\NoteEmbedding::query()->count();
        $indexedNotes = \App\Models\NoteEmbedding::query()->distinct()->count('note_id');

        return DoctorCheck::pass('semantic_search', 'Semantic search', false, sprintf('Workspaces %s send note text to %s; %d note(s) indexed (%d chunks).', implode(', ', $workspaces), $host, $indexedNotes, $chunks), [
            'workspaces' => $workspaces, 'provider_host' => $host, 'model' => (string) config('jotter.semantic.model'), 'indexed_notes' => $indexedNotes, 'chunks' => $chunks,
        ]);
    }

    /**
     * Instance backups (#390): when the nightly backup is on, the newest
     * archive must be under 48 hours old. Nightly or not, warn when the last
     * backup with vault files could not read one of them.
     */
    private function checkBackup(bool $databaseReachable): DoctorCheck
    {
        $directory = rtrim((string) config('jotter.backup.path'), '/');
        $archives = array_merge(glob($directory.'/jotter-backup-*.zip') ?: [], glob($directory.'/jotter-backup-*.zip'.\App\Domain\Backup\BackupCipher::EXTENSION) ?: []);
        $newest = $archives === [] ? null : max(array_map('filemtime', $archives));
        $details = ['path' => $directory, 'archives' => count($archives), 'newest_at' => $newest === null ? null : date(DATE_ATOM, (int) $newest)];

        $failed = $databaseReachable ? $this->vaultsMissingFromLastBackup() : [];
        $details['failed_vaults'] = $failed;
        $incomplete = $failed === [] ? '' : sprintf('The last backup is missing files of %s: the remote store could not be read. Test the connection in Administration → Storage, then run php artisan jotter:backup.', implode(', ', $failed));

        if (! (bool) config('jotter.backup.daily', false)) {
            if ($incomplete !== '') {
                return DoctorCheck::fail('backup', 'Instance backup', false, $incomplete, $details);
            }

            return DoctorCheck::pass('backup', 'Instance backup', false, $newest === null
                ? 'No nightly backup (JOTTER_BACKUP_DAILY=false) and no archive found; run php artisan jotter:backup or rely on the host backups.'
                : sprintf('No nightly backup; newest archive is from %s.', date('Y-m-d H:i', (int) $newest)), $details);
        }
        if ($newest === null || time() - (int) $newest > 48 * 3600) {
            return DoctorCheck::fail('backup', 'Instance backup', false, $newest === null
                ? 'JOTTER_BACKUP_DAILY=true but no archive exists yet in '.$directory.'.'
                : sprintf('The newest backup is from %s, more than 48 hours ago; check the scheduler and disk space.', date('Y-m-d H:i', (int) $newest)).($incomplete === '' ? '' : ' '.$incomplete), $details);
        }
        if ($incomplete !== '') {
            return DoctorCheck::fail('backup', 'Instance backup', false, $incomplete, $details);
        }

        return DoctorCheck::pass('backup', 'Instance backup', false, sprintf('Nightly backup on; newest archive %s, %d kept.', date('Y-m-d H:i', (int) $newest), count($archives)), $details);
    }

    /**
     * Read from the audit log, because the archive may be encrypted or moved away.
     * Database-only backups carry no `failed_vaults` and are passed over.
     *
     * @return list<string> workspace slugs
     */
    private function vaultsMissingFromLastBackup(): array
    {
        try {
            $last = \App\Models\AuditLog::query()
                ->where('event', \App\Domain\Audit\AuditEvent::INSTANCE_BACKED_UP->value)
                ->whereNotNull('metadata->failed_vaults')
                ->latest('id')->first();
        } catch (\Throwable) {
            return []; // No tables yet: the migrations check reports it.
        }

        return array_values(array_map('strval', (array) ($last?->metadata['failed_vaults'] ?? [])));
    }

    /**
     * LGPD art. 46: a backup holds every note and password hash. With nightly
     * backups on, it should be encrypted (JOTTER_BACKUP_KEY). A warning only.
     */
    private function checkBackupEncryption(): DoctorCheck
    {
        $cipher = \App\Domain\Backup\BackupCipher::fromConfig();
        $daily = (bool) config('jotter.backup.daily', false);
        $details = ['key_set' => $cipher->enabled(), 'daily' => $daily, 'previous_keys' => count((array) config('jotter.backup.previous_keys', []))];

        try {
            $cipher->assertUsable();
        } catch (\RuntimeException $exception) {
            return $cipher->enabled() || $details['previous_keys'] > 0
                ? DoctorCheck::fail('backup_encryption', 'Backup encryption', false, $exception->getMessage(), $details)
                : DoctorCheck::pass('backup_encryption', 'Backup encryption', false, 'No backup key set. '.$exception->getMessage(), $details);
        }

        if ($cipher->enabled()) {
            return DoctorCheck::pass('backup_encryption', 'Backup encryption', false, 'Backups are encrypted (*.zip.enc). Keep a copy of JOTTER_BACKUP_KEY off this server.', $details);
        }
        if ($daily) {
            return DoctorCheck::fail('backup_encryption', 'Backup encryption', false, 'Nightly backups are not encrypted: they hold every note and password hash. Set JOTTER_BACKUP_KEY (php artisan jotter:backup-key).', $details);
        }

        return DoctorCheck::pass('backup_encryption', 'Backup encryption', false, 'No backup key set; manual backups are plain ZIPs. Set JOTTER_BACKUP_KEY to encrypt them.', $details);
    }

    /**
     * Block 4c: the erasure log must be writable, or `tenant:delete` and
     * `user:delete` refuse to run (nothing is deleted without a tombstone).
     */
    private function checkErasureLog(): DoctorCheck
    {
        $path = \App\Domain\Privacy\ErasureLog::path();
        $entries = is_file($path) ? count((new \App\Domain\Privacy\ErasureLog)->entries()) : 0;
        $details = ['path' => $path, 'exists' => is_file($path), 'entries' => $entries, 'days' => (int) config('jotter.erasure_log.days', 400)];
        $writable = is_file($path) ? is_writable($path) : (is_dir(dirname($path)) ? is_writable(dirname($path)) : is_writable(dirname($path, 2)));

        if (! $writable) {
            return DoctorCheck::fail('erasure_log', 'Erasure log', false, sprintf('%s is not writable: deleting tenants or accounts will fail until it is.', $path), $details);
        }

        return DoctorCheck::pass('erasure_log', 'Erasure log', false, is_file($path)
            ? sprintf('%d tombstone(s); every backup carries a copy and jotter:restore replays it.', $entries)
            : 'No deletion recorded yet; the log is created at the first tenant:delete or user:delete.', $details);
    }

    /**
     * Workspace storage quotas (#390), from the last measured usage (no disk walk here).
     */
    private function checkQuotas(): DoctorCheck
    {
        $quota = app(\App\Domain\Quota\WorkspaceQuota::class);
        $full = [];
        $warning = [];
        foreach (\App\Models\Workspace::query()->whereNotNull('storage_bytes')->get() as $workspace) {
            $status = $quota->status($workspace);
            if ($status['exceeded']) {
                $full[] = $workspace->slug;
            } elseif ($status['warning']) {
                $warning[] = $workspace->slug.' ('.$status['percent'].'%)';
            }
        }
        $defaultMb = (int) config('jotter.quota.default_mb', 1024);
        $details = ['default_mb' => $defaultMb, 'full' => $full, 'warning' => $warning];

        if ($full !== [] || $warning !== []) {
            return DoctorCheck::fail('storage_quota', 'Workspace storage quotas', false, trim(
                ($full === [] ? '' : 'Full (writes that grow them are refused): '.implode(', ', $full).'. ')
                .($warning === [] ? '' : 'Near the quota: '.implode(', ', $warning).'.')
            ).' Raise with php artisan workspace:storage <slug> --quota=<MB>.', $details);
        }

        return DoctorCheck::pass('storage_quota', 'Workspace storage quotas', false, $defaultMb > 0
            ? sprintf('Every workspace is under %d%% of its quota (default %d MB).', (int) config('jotter.quota.warn_percent', 80), $defaultMb)
            : 'Unlimited by default (JOTTER_WORKSPACE_QUOTA_MB=0).', $details);
    }

    /**
     * Pluggable vault stores (#436): the state of every registered store, and a
     * store whose credentials no longer decrypt (APP_KEY rotated) must be reconnected.
     */
    private function checkVaultStores(bool $databaseReachable): DoctorCheck
    {
        $drivers = (new \App\Domain\Vault\Store\VaultStoreDrivers)->enabled();
        $details = ['drivers' => $drivers, 'stores' => []];
        $note = ' Rotating APP_KEY requires reconnecting every store (their credentials are encrypted with it).';

        if (! $databaseReachable || ! \Illuminate\Support\Facades\Schema::hasTable('vault_stores')) {
            return DoctorCheck::pass('vault_stores', 'Vault stores', false, 'Every workspace uses its local folder.', $details);
        }

        $problems = [];
        foreach (\App\Models\TenantVaultStore::query()->orderBy('id')->get() as $store) {
            $undecryptable = $store->decryptedCredentials() === null;
            $details['stores'][] = [
                'id' => $store->id,
                'tenant_id' => $store->tenant_id,
                'name' => $store->name,
                'driver' => $store->driver,
                'status' => $undecryptable ? 'reconnect' : $store->status,
                'workspaces' => $store->workspaces()->count(),
                'last_checked_at' => $store->last_checked_at?->toIso8601String(),
            ];

            if ($undecryptable) {
                $problems[] = "{$store->name}: credentials no longer decrypt (APP_KEY changed); reconnect it";
            } elseif ($store->status === \App\Models\TenantVaultStore::STATUS_FAILED) {
                $problems[] = "{$store->name}: last test failed";
            } elseif (! in_array($store->driver, $drivers, true)) {
                $problems[] = "{$store->name}: driver {$store->driver} is not in JOTTER_VAULT_DRIVERS";
            }
        }

        $moving = \App\Models\Workspace::query()->where('storage_state', 'moving')->pluck('slug')->all();
        $details['moving'] = $moving;

        if ($problems !== []) {
            return DoctorCheck::fail('vault_stores', 'Vault stores', false, implode('; ', $problems).'.'.$note, $details);
        }

        $count = count($details['stores']);

        return DoctorCheck::pass('vault_stores', 'Vault stores', false, $count === 0
            ? 'Every workspace uses its local folder.'
            : sprintf('%d store%s healthy%s.%s', $count, $count === 1 ? '' : 's', $moving === [] ? '' : '; moving: '.implode(', ', $moving), $note), $details);
    }

    /**
     * Block 4b: administrators reach everything, so their password alone
     * should not be enough. Judged only where two-step verification applies
     * (local provider); OIDC sign-ins rely on the identity provider's MFA.
     */
    /** The cron entry for this installation, with this PHP binary (hosts often run several PHP versions). */
    public static function cronLine(): string
    {
        return sprintf('* * * * * %s %s schedule:run', PHP_BINARY, base_path('artisan'));
    }

    /**
     * A fresh installation has no administrator, organization or workspace, so
     * nobody can use it (not even the admin panel). `jotter:install` creates them.
     */
    private function checkInstalled(bool $databaseReachable): DoctorCheck
    {
        $label = 'First organization and administrator';
        if (! $databaseReachable || ! \Illuminate\Support\Facades\Schema::hasTable('tenants')) {
            return DoctorCheck::pass('installed', $label, true, 'Skipped: the database is not reachable or not migrated.');
        }

        $details = [
            'tenants' => \App\Models\Tenant::query()->count(),
            'workspaces' => \App\Models\Workspace::query()->count(),
            'admins' => \App\Models\User::query()->where('is_admin', true)->count(),
        ];
        $missing = array_keys(array_filter($details, static fn (int $count): bool => $count === 0));
        if ($missing === [] || ((string) config('jotter.auth_provider', 'local') !== 'local' && $missing === ['admins'])) {
            return DoctorCheck::pass('installed', $label, true, sprintf('%d organization(s), %d workspace(s), %d administrator(s).', $details['tenants'], $details['workspaces'], $details['admins']), $details);
        }

        return DoctorCheck::fail('installed', $label, true, sprintf(
            'No %s yet. Run: php artisan jotter:install --admin-email=<you@example.com>',
            implode(', ', array_map(static fn (string $key): string => ['tenants' => 'organization', 'workspaces' => 'workspace', 'admins' => 'administrator'][$key], $missing)),
        ), $details);
    }

    private function checkAdminTwoFactor(bool $databaseReachable): DoctorCheck
    {
        if (! $databaseReachable || (string) config('jotter.auth_provider', 'local') !== 'local') {
            return DoctorCheck::pass('admin_two_factor', 'Administrator two-step verification', false, 'Not applicable: sign-in is handled by an identity provider, or the database is not reachable.');
        }

        $admins = \App\Models\User::query()->where('is_admin', true)->where('is_active', true)->get(['id', 'email', 'two_factor_secret', 'two_factor_confirmed_at']);
        $without = $admins->reject(static fn (\App\Models\User $user): bool => $user->hasTwoFactor())->pluck('email')->values()->all();
        $required = (bool) config('jotter.two_factor.required_for_admins', false);
        $details = ['admins' => $admins->count(), 'without_two_factor' => $without, 'required' => $required];

        if ($without === []) {
            return DoctorCheck::pass('admin_two_factor', 'Administrator two-step verification', false, sprintf('All %d active administrator(s) use two-step verification.', $admins->count()), $details);
        }

        return DoctorCheck::fail('admin_two_factor', 'Administrator two-step verification', false, sprintf(
            '%s without two-step verification: %s.%s',
            count($without) === 1 ? '1 administrator' : count($without).' administrators',
            implode(', ', $without),
            $required ? ' They must set it up before using Administration.' : ' Set JOTTER_2FA_REQUIRED_FOR_ADMINS=true to make it mandatory.',
        ), $details);
    }

    /**
     * LGPD art. 18 VI: people ask for deletion from "Your profile → Your data";
     * an administrator carries it out. Warns before the 30-day promise lapses.
     */
    private function checkDeletionRequests(bool $databaseReachable): DoctorCheck
    {
        if (! $databaseReachable) {
            return DoctorCheck::pass('deletion_requests', 'Account deletion requests', false, 'Skipped: the database is not reachable.');
        }

        $pending = \App\Models\User::query()->whereNotNull('deletion_requested_at')->orderBy('deletion_requested_at')->get(['id', 'email', 'deletion_requested_at']);
        $overdue = $pending->filter(static fn (\App\Models\User $user): bool => $user->deletion_requested_at->lt(now()->subDays(self::DELETION_REQUEST_WARN_DAYS)));
        $details = ['pending' => $pending->count(), 'older_than_days' => self::DELETION_REQUEST_WARN_DAYS, 'overdue_user_ids' => $overdue->pluck('id')->all()];

        if ($overdue->isNotEmpty()) {
            return DoctorCheck::fail('deletion_requests', 'Account deletion requests', false, sprintf(
                '%d request(s) older than %d days; the privacy policy promises 30. Delete in Administration → Users or with php artisan user:delete <e-mail>: %s.',
                $overdue->count(),
                self::DELETION_REQUEST_WARN_DAYS,
                $overdue->map(static fn (\App\Models\User $user): string => $user->email.' ('.$user->deletion_requested_at->toDateString().')')->implode(', '),
            ), $details);
        }

        return DoctorCheck::pass('deletion_requests', 'Account deletion requests', false, $pending->isEmpty()
            ? 'No pending requests.'
            : sprintf('%d pending, all newer than %d days.', $pending->count(), self::DELETION_REQUEST_WARN_DAYS), $details);
    }

    private function isProduction(): bool
    {
        return config('app.env') === 'production';
    }

    private function instanceSlug(): ?string
    {
        $slug = config('jotter.instance_slug');

        return is_string($slug) && trim($slug) !== '' ? trim($slug) : null;
    }

    private function checkPhpVersion(): DoctorCheck
    {
        $ok = version_compare(PHP_VERSION, self::MINIMUM_PHP_VERSION, '>=');

        return $ok
            ? DoctorCheck::pass('php_version', 'PHP version', true, 'PHP '.PHP_VERSION, ['version' => PHP_VERSION])
            : DoctorCheck::fail('php_version', 'PHP version', true, sprintf('PHP %s is below the required %s.', PHP_VERSION, self::MINIMUM_PHP_VERSION), ['version' => PHP_VERSION]);
    }

    private function checkPhpSecurity(): DoctorCheck
    {
        $status = self::phpSecurityStatus(PHP_VERSION, CarbonImmutable::today());

        return $status['passed']
            ? DoctorCheck::pass('php_security', 'PHP security updates', false, $status['message'], $status['details'])
            : DoctorCheck::fail('php_security', 'PHP security updates', false, $status['message'], $status['details']);
    }

    /**
     * Pure so it can be tested against any version and date. A warning, never a
     * failure: on shared hosting the PHP binary belongs to the host.
     *
     * @return array{passed: bool, message: string, details: array<string, mixed>}
     */
    public static function phpSecurityStatus(string $version, CarbonImmutable $today): array
    {
        $branch = implode('.', array_slice(explode('.', $version), 0, 2));
        $patched = self::PATCHED_PHP_RELEASES[$branch] ?? null;
        $endsOn = self::PHP_SECURITY_SUPPORT_ENDS[$branch] ?? null;
        $details = ['version' => $version, 'branch' => $branch, 'patched_release' => $patched, 'security_support_ends' => $endsOn];

        if ($patched === null || $endsOn === null) {
            $newer = version_compare($branch, array_key_last(self::PATCHED_PHP_RELEASES), '>');

            return $newer
                ? ['passed' => true, 'message' => sprintf('PHP %s is newer than the releases this check knows.', $version), 'details' => $details]
                : ['passed' => false, 'message' => sprintf('PHP %s no longer receives security fixes. Move the site to PHP %s.', $version, self::STANDARD_PHP_BRANCH), 'details' => $details];
        }

        $end = CarbonImmutable::parse($endsOn)->endOfDay();
        if ($today->greaterThan($end)) {
            return ['passed' => false, 'message' => sprintf('PHP %s stopped receiving security fixes on %s. Move the site to PHP %s.', $branch, $endsOn, self::STANDARD_PHP_BRANCH), 'details' => $details];
        }

        if (version_compare($version, $patched, '<')) {
            return ['passed' => false, 'message' => sprintf('PHP %s lacks the security fixes of 17 Dec 2026 (CVE-2026-151070, CVE-2026-128988, CVE-2026-151113, CVE-2026-150630 and others). Ask the host for PHP %s or later.', $version, $patched), 'details' => $details];
        }

        $daysLeft = (int) $today->diffInDays($end, true);
        $message = $daysLeft <= self::PHP_EOL_NOTICE_DAYS
            ? sprintf('PHP %s has the latest known security fixes; PHP %s security support ends on %s. Move the site to PHP %s.', $version, $branch, $endsOn, self::STANDARD_PHP_BRANCH)
            : sprintf('PHP %s has the latest known security fixes.', $version);
        if ($branch !== self::STANDARD_PHP_BRANCH && $daysLeft > self::PHP_EOL_NOTICE_DAYS) {
            $message .= sprintf(' Jotter is built and tested on PHP %s.', self::STANDARD_PHP_BRANCH);
        }

        return ['passed' => true, 'message' => $message, 'details' => $details];
    }

    /**
     * CVE-2026-151070: with a gb18030 connection, mysqlnd's escaping (and so
     * PDO_MySQL's emulated prepares, Laravel's default) can be bypassed into SQL
     * injection. The charset comes from DB_CHARSET.
     */
    private function checkDatabaseCharset(): DoctorCheck
    {
        $name = (string) config('database.default');
        $connection = (array) config("database.connections.{$name}", []);
        $driver = (string) ($connection['driver'] ?? '');

        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            return DoctorCheck::pass('database_charset', 'Database connection charset', true, sprintf('Not a MySQL connection (%s).', $driver), ['driver' => $driver]);
        }

        $charset = strtolower(trim((string) ($connection['charset'] ?? '')));
        $details = ['driver' => $driver, 'charset' => $charset];

        if (in_array($charset, self::UNSAFE_DATABASE_CHARSETS, true)) {
            return DoctorCheck::fail('database_charset', 'Database connection charset', true, sprintf("DB_CHARSET '%s' lets crafted input slip past query escaping (CVE-2026-151070). Set DB_CHARSET=utf8mb4.", $charset), $details);
        }

        if ($charset !== 'utf8mb4') {
            return DoctorCheck::fail('database_charset', 'Database connection charset', false, sprintf("DB_CHARSET is '%s'; use utf8mb4.", $charset === '' ? '(empty)' : $charset), $details);
        }

        return DoctorCheck::pass('database_charset', 'Database connection charset', true, 'utf8mb4', $details);
    }

    private function checkRequiredExtensions(): DoctorCheck
    {
        $missing = array_values(array_filter(self::REQUIRED_EXTENSIONS, static fn (string $extension): bool => ! extension_loaded($extension)));

        return $missing === []
            ? DoctorCheck::pass('php_extensions', 'Required PHP extensions', true, 'All required extensions are loaded.', ['required' => self::REQUIRED_EXTENSIONS])
            : DoctorCheck::fail('php_extensions', 'Required PHP extensions', true, 'Missing: '.implode(', ', $missing), ['missing' => $missing]);
    }

    private function checkRecommendedExtensions(): DoctorCheck
    {
        $missing = array_values(array_filter(self::RECOMMENDED_EXTENSIONS, static fn (string $extension): bool => ! extension_loaded($extension)));

        return $missing === []
            ? DoctorCheck::pass('php_recommended_extensions', 'Recommended PHP extensions', false, 'All recommended extensions are loaded.', ['recommended' => self::RECOMMENDED_EXTENSIONS])
            : DoctorCheck::fail('php_recommended_extensions', 'Recommended PHP extensions', false, 'Missing (optional features degrade): '.implode(', ', $missing), ['missing' => $missing]);
    }

    private function checkInstanceSlug(): DoctorCheck
    {
        $slug = $this->instanceSlug();

        return $slug !== null
            ? DoctorCheck::pass('instance_slug', 'APP_INSTANCE_SLUG', false, $slug, ['slug' => $slug])
            : DoctorCheck::fail('instance_slug', 'APP_INSTANCE_SLUG', false, 'Not set. Give each installation a unique slug so logs and diagnostics can be told apart.');
    }

    private function checkAppEnvironment(): DoctorCheck
    {
        $environment = (string) config('app.env');

        return $environment === 'production'
            ? DoctorCheck::pass('app_env', 'APP_ENV', false, 'production', ['environment' => $environment])
            : DoctorCheck::fail('app_env', 'APP_ENV', false, sprintf("APP_ENV is '%s'; production installations must set APP_ENV=production.", $environment), ['environment' => $environment]);
    }

    private function checkAppKey(): DoctorCheck
    {
        $key = (string) config('app.key');

        return trim($key) !== ''
            ? DoctorCheck::pass('app_key', 'APP_KEY', true, 'Set.')
            : DoctorCheck::fail('app_key', 'APP_KEY', true, 'APP_KEY is empty. Run `php artisan key:generate --force` once per installation.');
    }

    private function checkAppDebug(bool $isProduction): DoctorCheck
    {
        $debug = (bool) config('app.debug');

        if (! $debug) {
            return DoctorCheck::pass('app_debug', 'APP_DEBUG', $isProduction, 'false');
        }

        return DoctorCheck::fail('app_debug', 'APP_DEBUG', $isProduction, 'APP_DEBUG=true leaks stack traces and configuration; set APP_DEBUG=false in production.');
    }

    private function checkAppUrl(bool $isProduction): DoctorCheck
    {
        $url = (string) config('app.url');

        return str_starts_with(strtolower($url), 'https://')
            ? DoctorCheck::pass('app_url_https', 'APP_URL uses HTTPS', $isProduction, $url, ['url' => $url])
            : DoctorCheck::fail('app_url_https', 'APP_URL uses HTTPS', $isProduction, sprintf("APP_URL is '%s'; production installations must use an https:// URL.", $url), ['url' => $url]);
    }

    /**
     * LGPD art. 46 (security): the session cookie travels only over HTTPS and
     * the session payload stored in MySQL is encrypted. A warning, never
     * critical, so existing installations keep deploying.
     */
    private function checkSessionSecurity(): DoctorCheck
    {
        $secure = (bool) config('session.secure');
        $encrypted = (bool) config('session.encrypt');
        $httpOnly = (bool) config('session.http_only', true);
        $details = ['secure_cookie' => $secure, 'encrypt' => $encrypted, 'http_only' => $httpOnly];

        $missing = array_keys(array_filter([
            'SESSION_SECURE_COOKIE=true' => ! $secure,
            'SESSION_ENCRYPT=true' => ! $encrypted,
            'SESSION_HTTP_ONLY=true' => ! $httpOnly,
        ]));

        return $missing === []
            ? DoctorCheck::pass('session_security', 'Session cookie and storage', false, 'HTTPS-only, HttpOnly cookie; session payload encrypted.', $details)
            : DoctorCheck::fail('session_security', 'Session cookie and storage', false, 'Set '.implode(', ', $missing).' in .env (LGPD art. 46: protect personal data in transit and at rest).', $details);
    }

    /**
     * Logs may hold e-mail addresses and IPs. The `single` channel never
     * rotates, so they would be kept forever; `daily` deletes old files.
     */
    private function checkLogRetention(): DoctorCheck
    {
        $default = (string) config('logging.default');
        $channels = $default === 'stack'
            ? array_map('trim', (array) config('logging.channels.stack.channels', []))
            : [$default];
        $days = (int) config('logging.channels.daily.days', 14);
        $details = ['default' => $default, 'channels' => $channels, 'daily_days' => $days];

        if (in_array('single', $channels, true)) {
            return DoctorCheck::fail('log_retention', 'Log retention', false, 'The `single` log channel never rotates, so personal data in logs (e-mails, IPs) is kept forever. Set LOG_STACK=daily and LOG_DAILY_DAYS (e.g. 14).', $details);
        }
        if (in_array('daily', $channels, true) && $days <= 0) {
            return DoctorCheck::fail('log_retention', 'Log retention', false, 'LOG_DAILY_DAYS=0 keeps every daily log file; set a number of days (e.g. 14).', $details);
        }

        return DoctorCheck::pass('log_retention', 'Log retention', false, in_array('daily', $channels, true)
            ? sprintf('Daily log files are deleted after %d days.', $days)
            : sprintf('Log channel(s): %s.', implode(', ', $channels)), $details);
    }

    /**
     * Marco Civil da Internet art. 15: a commercial application provider keeps
     * access records (date, time, IP) for six months. Only judged when the
     * installation publishes Terms/Privacy texts, i.e. offers a service to
     * others; a personal self-hosted installation is not asked to keep more.
     */
    private function checkAccessLogRetention(): DoctorCheck
    {
        $auditDays = max(1, (int) config('jotter.audit.retention_days', 90));
        $accessDays = max($auditDays, (int) (config('jotter.audit.access_retention_days') ?? $auditDays));
        $details = ['audit_days' => $auditDays, 'access_days' => $accessDays, 'required_days' => self::ACCESS_RECORD_DAYS];

        if ($accessDays >= self::ACCESS_RECORD_DAYS) {
            return DoctorCheck::pass('access_log_retention', 'Access records (Marco Civil)', false, sprintf('Access records are kept %d days.', $accessDays), $details);
        }
        if (! LegalTerms::linksConfigured()) {
            return DoctorCheck::pass('access_log_retention', 'Access records (Marco Civil)', false, sprintf('Access records are kept %d days. A service offered to others must keep them 6 months: set JOTTER_ACCESS_LOG_RETENTION_DAYS=%d.', $accessDays, self::ACCESS_RECORD_DAYS), $details);
        }

        return DoctorCheck::fail('access_log_retention', 'Access records (Marco Civil)', false, sprintf('Access records are kept only %d days, but Marco Civil art. 15 requires 6 months for a service offered to others. Set JOTTER_ACCESS_LOG_RETENTION_DAYS=%d.', $accessDays, self::ACCESS_RECORD_DAYS), $details);
    }

    /**
     * @return list<string>
     */
    private function storageDirectories(): array
    {
        return [
            storage_path(),
            storage_path('app'),
            storage_path('framework/cache'),
            storage_path('framework/sessions'),
            storage_path('framework/views'),
            storage_path('logs'),
        ];
    }

    /**
     * @param  list<string>  $directories
     */
    private function checkWritable(string $id, string $label, array $directories): DoctorCheck
    {
        $problems = [];
        foreach ($directories as $directory) {
            if (! is_dir($directory)) {
                $problems[] = $directory.' (missing)';
            } elseif (! is_writable($directory)) {
                $problems[] = $directory.' (not writable)';
            }
        }

        return $problems === []
            ? DoctorCheck::pass($id, $label, true, 'Writable.', ['directories' => $directories])
            : DoctorCheck::fail($id, $label, true, implode('; ', $problems), ['problems' => $problems]);
    }

    private function vaultBasePath(): string
    {
        return (string) config('vault.base_path');
    }

    private function checkVaultPath(): DoctorCheck
    {
        $path = $this->vaultBasePath();
        $details = ['path' => $path, 'explicit' => $path !== storage_path('app/vaults')];

        if (trim($path) === '') {
            return DoctorCheck::fail('vault_path', 'VAULT_BASE_PATH', true, 'VAULT_BASE_PATH resolves to an empty path.', $details);
        }

        if (! is_dir($path)) {
            return DoctorCheck::fail('vault_path', 'VAULT_BASE_PATH', true, sprintf('%s does not exist or is not a directory.', $path), $details);
        }

        if (! is_writable($path)) {
            return DoctorCheck::fail('vault_path', 'VAULT_BASE_PATH', true, sprintf('%s is not writable by PHP.', $path), $details);
        }

        return DoctorCheck::pass('vault_path', 'VAULT_BASE_PATH', true, $path, $details);
    }

    private function checkVaultOutsideDocumentRoot(): DoctorCheck
    {
        // realpath('') resolves to the working directory; never let an empty path pass.
        $vault = trim($this->vaultBasePath()) === '' ? false : realpath($this->vaultBasePath());
        $documentRoot = realpath(public_path());
        $details = ['vault' => $vault ?: $this->vaultBasePath(), 'document_root' => $documentRoot ?: public_path()];

        if ($vault === false || $documentRoot === false) {
            return DoctorCheck::fail('vault_outside_docroot', 'Vault outside document root', true, 'Cannot resolve the vault or document root path.', $details);
        }

        $inside = $vault === $documentRoot || str_starts_with($vault.DIRECTORY_SEPARATOR, $documentRoot.DIRECTORY_SEPARATOR);

        return $inside
            ? DoctorCheck::fail('vault_outside_docroot', 'Vault outside document root', true, sprintf('%s is inside the document root %s; notes would be served as static files.', $vault, $documentRoot), $details)
            : DoctorCheck::pass('vault_outside_docroot', 'Vault outside document root', true, 'Vault is not under public/.', $details);
    }

    private function checkVaultDiskSpace(): DoctorCheck
    {
        $path = $this->vaultBasePath();
        $free = is_dir($path) ? @disk_free_space($path) : false;

        if ($free === false) {
            return DoctorCheck::fail('vault_disk_space', 'Vault free disk space', false, 'Could not determine free disk space for the vault path.', ['path' => $path]);
        }

        $details = ['path' => $path, 'free_bytes' => (int) $free, 'free_human' => $this->humanBytes((int) $free)];

        if ($free < self::DISK_CRITICAL_BYTES) {
            return DoctorCheck::fail('vault_disk_space', 'Vault free disk space', true, sprintf('Only %s free; writes will start failing.', $details['free_human']), $details);
        }

        if ($free < self::DISK_WARNING_BYTES) {
            return DoctorCheck::fail('vault_disk_space', 'Vault free disk space', false, sprintf('%s free; below the 1 GiB comfort margin.', $details['free_human']), $details);
        }

        return DoctorCheck::pass('vault_disk_space', 'Vault free disk space', true, $details['free_human'].' free', $details);
    }

    private function checkDatabase(): DoctorCheck
    {
        $connection = (string) config('database.default');

        try {
            DB::connection()->select('select 1');

            return DoctorCheck::pass('database', 'Database connection', true, sprintf('Connected (%s).', $connection), ['connection' => $connection]);
        } catch (\Throwable $exception) {
            return DoctorCheck::fail('database', 'Database connection', true, 'Cannot connect: '.$this->sanitize($exception->getMessage()), ['connection' => $connection]);
        }
    }

    private function checkPendingMigrations(bool $databaseReachable): DoctorCheck
    {
        if (! $databaseReachable) {
            return DoctorCheck::fail('migrations', 'Pending migrations', true, 'Skipped: database unavailable.');
        }

        try {
            if (! $this->migrator->repositoryExists()) {
                $pending = array_keys($this->migrator->getMigrationFiles($this->migrationPaths()));
            } else {
                $ran = $this->migrator->getRepository()->getRan();
                $pending = array_values(array_diff(array_keys($this->migrator->getMigrationFiles($this->migrationPaths())), $ran));
            }
        } catch (\Throwable $exception) {
            return DoctorCheck::fail('migrations', 'Pending migrations', true, 'Could not read migration state: '.$this->sanitize($exception->getMessage()));
        }

        return $pending === []
            ? DoctorCheck::pass('migrations', 'Pending migrations', true, 'None.')
            : DoctorCheck::fail('migrations', 'Pending migrations', true, sprintf('%d pending; run `php artisan migrate --force`.', count($pending)), ['pending' => $pending]);
    }

    /**
     * @return list<string>
     */
    private function migrationPaths(): array
    {
        return array_values(array_unique(array_merge($this->migrator->paths(), [database_path('migrations')])));
    }

    private function checkMailer(): DoctorCheck
    {
        $mailer = (string) config('mail.default');

        return $mailer !== 'log'
            ? DoctorCheck::pass('mail_mailer', 'MAIL_MAILER', false, $mailer, ['mailer' => $mailer])
            : DoctorCheck::fail('mail_mailer', 'MAIL_MAILER', false, 'MAIL_MAILER=log: notification emails are recorded as skipped and never delivered.', ['mailer' => $mailer]);
    }

    private function checkMailFrom(): DoctorCheck
    {
        $address = trim((string) config('mail.from.address'));
        $details = ['address' => $address];

        if ($address === '' || str_ends_with($address, '@example.com')) {
            return DoctorCheck::fail('mail_from', 'MAIL_FROM_ADDRESS', false, 'Not set (or a placeholder): transactional e-mails cannot be sent without a verified sender.', $details);
        }

        return DoctorCheck::pass('mail_from', 'MAIL_FROM_ADDRESS', false, $address, $details);
    }

    private function checkScheduler(): DoctorCheck
    {
        $lastRun = SchedulerHeartbeat::lastRunAt();
        $details = ['last_run_at' => $lastRun?->toIso8601String(), 'max_age_minutes' => self::SCHEDULER_MAX_AGE_MINUTES];

        if ($lastRun === null) {
            return DoctorCheck::fail('scheduler', 'Scheduler heartbeat', true, 'No `schedule:run` recorded yet. Add the per-minute cron entry for this installation: '.self::cronLine(), $details);
        }

        $ageMinutes = $lastRun->diffInMinutes(CarbonImmutable::now());
        $details['age_minutes'] = (int) floor($ageMinutes);

        return $ageMinutes <= self::SCHEDULER_MAX_AGE_MINUTES
            ? DoctorCheck::pass('scheduler', 'Scheduler heartbeat', true, sprintf('Last run %s.', $lastRun->diffForHumans()), $details)
            : DoctorCheck::fail('scheduler', 'Scheduler heartbeat', true, sprintf('Last run %s; the cron entry is missing or stalled.', $lastRun->diffForHumans()), $details);
    }

    private function humanBytes(int $bytes): string
    {
        $units = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
        $value = (float) $bytes;
        $unit = 0;
        while ($value >= 1024 && $unit < count($units) - 1) {
            $value /= 1024;
            $unit++;
        }

        return sprintf($unit === 0 ? '%d %s' : '%.1f %s', $value, $units[$unit]);
    }

    /**
     * Keep credentials out of diagnostics: PDO messages can echo the DSN.
     */
    private function sanitize(string $message): string
    {
        $message = preg_replace('/password=[^;\s]*/i', 'password=***', $message) ?? $message;

        return mb_substr(trim($message), 0, 200);
    }
}
