<?php

namespace App\Domain\Vault;

use App\Domain\Vault\Store\VaultStoreResolver;
use App\Domain\Audit\AuditEvent;
use App\Domain\Audit\AuditRecorder;
use App\Models\Workspace;
use InvalidArgumentException;
use RuntimeException;
use ZipArchive;

final class VaultExtractor
{
    private const MAX_ENTRY_COUNT = 5000;

    private const MAX_TOTAL_UNCOMPRESSED_SIZE = 104_857_600; // 100 MB

    private const ALLOWED_EXTENSIONS = [
        'md', 'markdown', 'txt',
        'png', 'jpg', 'jpeg', 'gif', 'svg', 'webp',
        'pdf', 'json',
    ];

    private const DISALLOWED_EXTENSIONS = [
        'php', 'phtml', 'php3', 'php4', 'php5', 'phar', 'inc',
        'sh', 'bash', 'exe', 'bat', 'cmd', 'js', 'py', 'pl', 'rb',
    ];

    public function __construct(
        private readonly VaultPathGuard $pathGuard,
        private readonly AuditRecorder $auditRecorder,
        private readonly ImportPathNormalizer $normalizer = new ImportPathNormalizer,
    ) {}

    /**
     * Extracts and validates an archive (ZIP or JSON backup) into the workspace vault.
     *
     * @return array{extracted: list<string>, skipped: list<string>, errors: list<string>}
     */
    public function extract(Workspace $workspace, string $archivePath, bool $overwrite = false, ImportSource $source = ImportSource::GENERIC): array
    {
        if (! file_exists($archivePath)) {
            throw new InvalidArgumentException("Archive file does not exist: {$archivePath}");
        }
        \App\Domain\Vault\Store\WorkspaceStorageMoving::assertWritable($workspace);

        $ext = strtolower(pathinfo($archivePath, PATHINFO_EXTENSION));
        if ($ext === 'json') {
            return $this->processJsonBackup($workspace, $archivePath, $overwrite);
        }

        $zip = new ZipArchive;
        $openResult = $zip->open($archivePath);
        if ($openResult !== true) {
            throw new RuntimeException("Failed to open zip archive, error code: {$openResult}");
        }

        try {
            $result = $this->processZip($workspace, $zip, $overwrite, $source);
            app(\App\Domain\Quota\WorkspaceQuota::class)->measure($workspace);

            return $result;
        } finally {
            $zip->close();
        }
    }

    /**
     * @return array{extracted: list<string>, skipped: list<string>, errors: list<string>}
     */
    private function processJsonBackup(Workspace $workspace, string $jsonPath, bool $overwrite): array
    {
        $raw = file_get_contents($jsonPath);
        $data = json_decode($raw, true);

        if (! is_array($data) || ! isset($data['version'])) {
            throw new InvalidArgumentException('Invalid JSON backup schema: missing version header');
        }

        if ($data['version'] !== '1.0') {
            throw new InvalidArgumentException("Unsupported JSON backup format version: {$data['version']}");
        }

        $notes = $data['notes'] ?? [];
        app(\App\Domain\Quota\WorkspaceQuota::class)->assertCanGrow($workspace, (int) array_sum(array_map(
            static fn ($note): int => is_array($note) ? strlen((string) ($note['content'] ?? '')) : 0,
            is_array($notes) ? $notes : [],
        )));
        $extracted = [];
        $skipped = [];
        $errors = [];
        $store = app(VaultStoreResolver::class)->for($workspace);

        foreach ($notes as $note) {
            $name = $note['path'] ?? null;
            $content = $note['content'] ?? '';

            if (! $name) {
                continue;
            }

            try {
                $relative = $this->pathGuard->normalize($workspace, $name, mustBeMarkdown: false);
                $occupied = $store->stat($relative) !== null || $store->isDirectory($relative);
            } catch (\Throwable $e) {
                $errors[] = "Zip-slip path traversal rejected: {$name}";
                $skipped[] = $name;

                continue;
            }

            if (! $overwrite && $occupied) {
                $skipped[] = $name;

                continue;
            }

            if (str_ends_with(strtolower($relative), '.md') && ($refusal = $this->secretIn($workspace, $relative, (string) $content)) !== null) {
                $errors[] = $refusal;
                $skipped[] = $name;

                continue;
            }

            try {
                $store->write($relative, (string) $content);
            } catch (\Throwable) {
                $errors[] = "Zip-slip path traversal rejected: {$name}";
                $skipped[] = $name;

                continue;
            }
            $extracted[] = $name;
        }

        return [
            'extracted' => $extracted,
            'skipped' => $skipped,
            'errors' => $errors,
        ];
    }

    /**
     * @return array{extracted: list<string>, skipped: list<string>, errors: list<string>}
     */
    private function processZip(Workspace $workspace, ZipArchive $zip, bool $overwrite, ImportSource $source = ImportSource::GENERIC): array
    {
        $numFiles = $zip->numFiles;

        // Obsidian and Notion exports usually wrap everything in one folder.
        $rootPrefix = null;
        if ($source !== ImportSource::GENERIC) {
            $entryNames = [];
            for ($i = 0; $i < $numFiles; $i++) {
                $entryName = (string) $zip->getNameIndex($i);
                if ($entryName !== '' && ! str_ends_with($entryName, '/')) {
                    $entryNames[] = $entryName;
                }
            }
            $rootPrefix = $this->normalizer->detectRootDirectory($entryNames);
        }
        if ($numFiles > self::MAX_ENTRY_COUNT) {
            $this->auditRecorder->record(
                AuditEvent::VAULT_PATH_TRAVERSAL_REJECTED,
                $workspace->tenant_id,
                $workspace->id,
                null,
                ['reason' => 'max_entry_count_exceeded', 'count' => $numFiles]
            );
            throw new RuntimeException('Archive exceeds maximum allowed entry count of '.self::MAX_ENTRY_COUNT);
        }

        $store = app(VaultStoreResolver::class)->for($workspace);
        $totalSize = 0;
        $validEntries = [];
        $errors = [];
        $skipped = [];
        $extracted = [];

        for ($i = 0; $i < $numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (! $stat) {
                continue;
            }

            $entryName = $stat['name'];

            if (str_ends_with($entryName, '/')) {
                continue;
            }

            $name = $this->normalizer->normalize($source, $entryName, $rootPrefix);
            if ($name === null) {
                $skipped[] = $entryName;

                continue;
            }

            $externalAttr = 0;
            $opsys = 0;
            $zip->getExternalAttributesIndex($i, $opsys, $externalAttr);
            if ($opsys === 3 && (($externalAttr >> 16) & 0170000) === 0120000) {
                $this->auditRecorder->record(
                    AuditEvent::VAULT_PATH_TRAVERSAL_REJECTED,
                    $workspace->tenant_id,
                    $workspace->id,
                    null,
                    ['reason' => 'symlink_entry_prohibited', 'target' => $name]
                );
                $errors[] = "Symlink entry prohibited: {$name}";
                $skipped[] = $name;

                continue;
            }

            if (str_contains($name, "\0") || str_contains($name, '\\') || preg_match('/\.[ \.]+$|^\.\.|\/\.\.\//', $name)) {
                $this->auditRecorder->record(
                    AuditEvent::VAULT_PATH_TRAVERSAL_REJECTED,
                    $workspace->tenant_id,
                    $workspace->id,
                    null,
                    ['reason' => 'invalid_path_encoding', 'target' => $name]
                );
                $errors[] = "Invalid or aliased path rejected: {$name}";
                $skipped[] = $name;

                continue;
            }

            try {
                $relative = $this->pathGuard->normalize($workspace, $name, mustBeMarkdown: false);
                $occupied = $store->stat($relative) !== null || $store->isDirectory($relative);
            } catch (\Throwable $e) {
                $this->auditRecorder->record(
                    AuditEvent::VAULT_PATH_TRAVERSAL_REJECTED,
                    $workspace->tenant_id,
                    $workspace->id,
                    null,
                    ['reason' => 'path_traversal_zip_slip', 'target' => $name]
                );
                $errors[] = "Zip-slip path traversal rejected: {$name}";
                $skipped[] = $name;

                continue;
            }

            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (in_array($ext, self::DISALLOWED_EXTENSIONS, true) || ! in_array($ext, self::ALLOWED_EXTENSIONS, true)) {
                $this->auditRecorder->record(
                    AuditEvent::VAULT_PATH_TRAVERSAL_REJECTED,
                    $workspace->tenant_id,
                    $workspace->id,
                    null,
                    ['reason' => 'disallowed_extension', 'extension' => $ext, 'target' => $name]
                );
                $errors[] = "Disallowed file type: {$name}";
                $skipped[] = $name;

                continue;
            }

            if (! $overwrite && $occupied) {
                $skipped[] = $name;

                continue;
            }

            $uncompressedSize = $stat['size'];
            $totalSize += $uncompressedSize;

            if ($totalSize > self::MAX_TOTAL_UNCOMPRESSED_SIZE) {
                $this->auditRecorder->record(
                    AuditEvent::VAULT_PATH_TRAVERSAL_REJECTED,
                    $workspace->tenant_id,
                    $workspace->id,
                    null,
                    ['reason' => 'max_total_size_exceeded', 'total_size' => $totalSize]
                );
                throw new RuntimeException('Archive total size exceeds maximum limit of '.self::MAX_TOTAL_UNCOMPRESSED_SIZE.' bytes');
            }

            $validEntries[] = [
                'index' => $i,
                'entry' => $entryName,
                'name' => $name,
                'destination' => $relative,
                'rewrite' => $source === ImportSource::NOTION && in_array($ext, ['md', 'markdown'], true),
            ];
        }

        // Storage quota (#390): the whole archive must fit before anything is written.
        app(\App\Domain\Quota\WorkspaceQuota::class)->assertCanGrow($workspace, $totalSize);

        foreach ($validEntries as $entry) {
            $stream = $zip->getStream($entry['entry']);
            if (! $stream) {
                $errors[] = "Failed to stream entry: {$entry['name']}";
                $skipped[] = $entry['name'];

                continue;
            }

            try {
                if ($entry['rewrite'] || str_ends_with(strtolower((string) $entry['destination']), '.md')) {
                    $markdown = (string) stream_get_contents($stream);
                    if ($entry['rewrite']) {
                        $markdown = $this->normalizer->rewriteNotionMarkdown($markdown);
                    }
                    if (($refusal = $this->secretIn($workspace, (string) $entry['destination'], $markdown)) !== null) {
                        $errors[] = $refusal;
                        $skipped[] = $entry['name'];

                        continue;
                    }
                    $store->write($entry['destination'], $markdown);
                } else {
                    $store->writeStream($entry['destination'], $stream);
                }
            } catch (\Throwable) {
                $errors[] = "Failed to open output destination: {$entry['destination']}";
                $skipped[] = $entry['name'];

                continue;
            } finally {
                fclose($stream);
            }

            $extracted[] = $entry['name'];
        }

        return [
            'extracted' => $extracted,
            'skipped' => $skipped,
            'errors' => $errors,
        ];
    }

    /** #473: the refusal message for an imported note that carries a credential, or null. */
    private function secretIn(Workspace $workspace, string $path, string $markdown): ?string
    {
        try {
            app(\App\Domain\Security\SecretScanner::class)->assertClean($markdown, $path);
        } catch (\App\Domain\Security\SecretDetected $refusal) {
            \App\Domain\Security\SecretScanner::audit($refusal, $workspace, request()->attributes->get('authenticated_subject')?->subjectId, 'import');

            return $refusal->getMessage();
        }

        return null;
    }
}
