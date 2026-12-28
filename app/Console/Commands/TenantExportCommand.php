<?php

namespace App\Console\Commands;

use App\Console\Concerns\WritesRawLines;
use App\Domain\Provisioning\TenantExporter;
use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

final class TenantExportCommand extends Command
{
    use WritesRawLines;

    protected $signature = 'tenant:export
        {slug : Tenant slug}
        {--to= : Output ZIP path (default: storage/app/private/exports/<slug>-<timestamp>.zip)}
        {--encrypt : AES-256 encrypt every entry with a generated password, printed once}
        {--password-env= : With --encrypt, read the password from this environment variable instead (at least 12 characters)}
        {--json : Emit JSON}';

    protected $description = 'Export a whole tenant (vault files, JSON backups, manifest) as one portable ZIP.';

    public function handle(TenantExporter $exporter): int
    {
        $tenant = Tenant::query()->where('slug', $this->argument('slug'))->first();
        if ($tenant === null) {
            $this->error(sprintf('Tenant [%s] was not found.', $this->argument('slug')));

            return self::FAILURE;
        }

        $to = (string) ($this->option('to') ?: storage_path('app/private/exports/'.$tenant->slug.'-'.now()->format('Ymd-His').'.zip'));
        if (str_starts_with($to, public_path())) {
            $this->error('Refusing to write the export under the document root.');

            return self::FAILURE;
        }

        $password = null;
        $generated = false;
        if ($this->option('password-env') && ! $this->option('encrypt')) {
            $this->error('--password-env needs --encrypt.');

            return self::FAILURE;
        }
        if ($this->option('encrypt')) {
            if (! TenantExporter::supportsEncryption()) {
                $this->error('This PHP zip extension cannot write AES-256 encrypted ZIPs.');

                return self::FAILURE;
            }
            if ($this->option('password-env')) {
                // Read by name so the password never shows in the shell history or the process list.
                $name = (string) $this->option('password-env');
                $value = getenv($name);
                if (! is_string($value) || $value === '') {
                    $this->error(sprintf('Environment variable [%s] is not set.', $name));

                    return self::FAILURE;
                }
                if (mb_strlen($value) < TenantExporter::MIN_PASSWORD_LENGTH) {
                    $this->error(sprintf('The password in [%s] must have at least %d characters.', $name, TenantExporter::MIN_PASSWORD_LENGTH));

                    return self::FAILURE;
                }
                $password = $value;
            } else {
                $password = Str::password(24, symbols: false);
                $generated = true;
            }
        }

        $summary = $exporter->export($tenant, $to, $password);

        if ($this->option('json')) {
            $payload = ['tenant' => $tenant->slug] + $summary;
            if ($generated) {
                $payload['password'] = $password;
            }
            $this->rawLine((string) json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->info(sprintf('Exported tenant %s: %d workspace(s), %d file(s), %s.', $tenant->slug, $summary['workspaces'], $summary['files'], $this->humanBytes($summary['bytes'])));
        $this->line('  '.$summary['path']);
        if ($summary['encrypted']) {
            $this->line('  Encrypted with AES-256. Open it with 7-Zip, WinRAR or Keka.');
        }
        if ($generated) {
            $this->warn('  Password (shown only now, send it apart from the file): '.$password);
        }

        return self::SUCCESS;
    }

    private function humanBytes(int $bytes): string
    {
        $units = ['B', 'KiB', 'MiB', 'GiB'];
        $value = (float) $bytes;
        $unit = 0;
        while ($value >= 1024 && $unit < count($units) - 1) {
            $value /= 1024;
            $unit++;
        }

        return sprintf($unit === 0 ? '%d %s' : '%.1f %s', $value, $units[$unit]);
    }
}
