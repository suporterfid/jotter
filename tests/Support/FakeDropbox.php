<?php

namespace Tests\Support;

use App\Domain\Vault\Store\Dropbox\DropboxContentHash;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * An in-memory Dropbox API for tests (#527): the RPC and content routes the
 * driver uses, case-insensitive paths, `rev` per write, `strict_conflict`,
 * plus injected failures (rate limits, outages, expired tokens).
 */
final class FakeDropbox
{
    public const API = 'https://api.dropboxapi.com';

    public const CONTENT = 'https://content.dropboxapi.com';

    /** @var array<string, array{display: string, body: string, rev: string, modified: string}> keyed by lower-case path */
    public array $files = [];

    /** @var array<string, string> lower-case path => display path */
    public array $folders = [];

    /** @var array<string, int> */
    public array $calls = [];

    /** @var list<array{route: string, status: int, summary: string, retryAfter: ?string}> */
    private array $failures = [];

    /** @var list<string> */
    private array $tokens = [];

    private int $revCounter = 0x1000;

    private int $tokenCounter = 0;

    private bool $expireNext = false;

    public string $accountId = 'dbid:FAKE1';

    /** users/get_space_usage: bytes allocated to the account (null = an allocation Jotter cannot read). */
    public ?int $allocated = 2 * 1024 * 1024 * 1024;

    /** When set, list_folder pages hold at most this many entries, whatever `limit` asks. */
    public ?int $pageSize = null;

    /** @var list<array<string, mixed>> the change feed: metadata of every change, in order */
    private array $log = [];

    private bool $resetCursors = false;

    public static function install(): self
    {
        $fake = new self;
        Http::fake(fn (Request $request) => $fake->handle($request));

        return $fake;
    }

    /** Someone edits the file in the Dropbox app (outside Jotter). */
    public function putExternal(string $path, string $body): string
    {
        return $this->store($path, $body)['rev'];
    }

    /** Someone deletes a file or a folder in the Dropbox app. */
    public function deleteExternal(string $path): void
    {
        $key = mb_strtolower($path);
        if (isset($this->files[$key])) {
            unset($this->files[$key]);
        } else {
            foreach (array_keys($this->files) as $file) {
                if (str_starts_with($file, $key.'/')) {
                    unset($this->files[$file]);
                }
            }
            foreach (array_keys($this->folders) as $folder) {
                if ($folder === $key || str_starts_with($folder, $key.'/')) {
                    unset($this->folders[$folder]);
                }
            }
        }
        $this->log[] = ['.tag' => 'deleted', 'path_display' => $path, 'path_lower' => $key, 'name' => basename($path)];
    }

    /** Every cursor Dropbox handed out expires (`reset`). */
    public function resetCursors(): void
    {
        $this->resetCursors = true;
    }

    public function body(string $path): ?string
    {
        return $this->files[mb_strtolower($path)]['body'] ?? null;
    }

    public function failNext(string $route, int $status, string $summary = '', ?string $retryAfter = null): void
    {
        $this->failures[] = ['route' => $route, 'status' => $status, 'summary' => $summary, 'retryAfter' => $retryAfter];
    }

    public function expireAccessTokens(): void
    {
        $this->expireNext = true;
    }

    public bool $revoked = false;

    private function revoke(): mixed
    {
        $this->revoked = true;
        $this->tokens = [];

        return Http::response(null);
    }

    public function count(string $route): int
    {
        return $this->calls[$route] ?? 0;
    }

    public function handle(Request $request): mixed
    {
        $url = $request->url();
        if ($url === self::API.'/oauth2/token') {
            $token = 'sl.fake-'.(++$this->tokenCounter);
            $this->tokens[] = $token;

            return Http::response(['access_token' => $token, 'expires_in' => 14400, 'token_type' => 'bearer']);
        }

        $route = (string) preg_replace('#^https://(api|content)\.dropboxapi\.com/2/#', '', $url);
        $this->calls[$route] = ($this->calls[$route] ?? 0) + 1;

        $bearer = substr((string) ($request->header('Authorization')[0] ?? ''), 7);
        if ($this->expireNext) {
            $this->expireNext = false;
            $this->tokens = [];

            return $this->error(401, 'expired_access_token/');
        }
        if (! in_array($bearer, $this->tokens, true)) {
            return $this->error(401, 'invalid_access_token/');
        }

        foreach ($this->failures as $i => $failure) {
            if ($failure['route'] === $route) {
                unset($this->failures[$i]);
                $this->failures = array_values($this->failures);

                return Http::response(
                    ['error_summary' => $failure['summary'], 'error' => ['.tag' => explode('/', $failure['summary'])[0] ?: 'other']],
                    $failure['status'],
                    $failure['retryAfter'] !== null ? ['Retry-After' => $failure['retryAfter']] : [],
                );
            }
        }

        $isContent = str_starts_with($url, self::CONTENT);
        $args = $isContent
            ? (array) json_decode((string) ($request->header('Dropbox-API-Arg')[0] ?? '{}'), true)
            : (array) json_decode($request->body() ?: 'null', true);

        return match ($route) {
            'files/upload' => $this->upload($args, $request->body()),
            'files/download' => $this->download($args),
            'files/get_metadata' => $this->getMetadata($args),
            'files/delete_v2' => $this->delete($args),
            'files/move_v2' => $this->move($args),
            'files/create_folder_v2' => $this->createFolder($args),
            'files/list_folder' => $this->listFolder($args),
            'files/list_folder/continue' => $this->listContinue($args),
            'users/get_current_account' => Http::response(['account_id' => $this->accountId, 'name' => ['display_name' => 'Fake'], 'email' => 'fake@example.com']),
            'auth/token/revoke' => $this->revoke(),
            'users/get_space_usage' => Http::response([
                'used' => array_sum(array_map(static fn (array $file): int => strlen($file['body']), $this->files)),
                'allocation' => $this->allocated === null
                    ? ['.tag' => 'other']
                    : ['.tag' => 'individual', 'allocated' => $this->allocated],
            ]),
            default => Http::response(['error_summary' => 'unknown route '.$route], 400),
        };
    }

    /**
     * @param  array<string, mixed>  $args
     */
    private function upload(array $args, string $body): mixed
    {
        $path = (string) $args['path'];
        $key = mb_strtolower($path);
        if (isset($this->folders[$key])) {
            return $this->error(409, 'path/conflict/folder/');
        }
        $existing = $this->files[$key] ?? null;
        $mode = $args['mode'] ?? 'add';
        $tag = is_array($mode) ? (string) $mode['.tag'] : (string) $mode;

        if ($tag === 'add' && $existing !== null) {
            if (($args['strict_conflict'] ?? false) || $existing['body'] !== $body) {
                return $this->error(409, 'path/conflict/file/');
            }
        }
        if ($tag === 'update' && ($existing === null || $existing['rev'] !== (string) $mode['update'])) {
            return $this->error(409, 'path/conflict/file/');
        }

        return Http::response($this->metadata($this->store($path, $body)));
    }

    /**
     * @param  array<string, mixed>  $args
     */
    private function download(array $args): mixed
    {
        $file = $this->files[mb_strtolower((string) $args['path'])] ?? null;
        if ($file === null) {
            return $this->error(409, 'path/not_found/');
        }

        return Http::response($file['body'], 200, [
            'Content-Type' => 'application/octet-stream',
            'Dropbox-API-Result' => json_encode($this->metadata($file)),
        ]);
    }

    /**
     * @param  array<string, mixed>  $args
     */
    private function getMetadata(array $args): mixed
    {
        $key = mb_strtolower((string) $args['path']);
        if (isset($this->files[$key])) {
            return Http::response($this->metadata($this->files[$key]));
        }
        if (isset($this->folders[$key])) {
            return Http::response(['.tag' => 'folder', 'path_display' => $this->folders[$key], 'path_lower' => $key, 'name' => basename($this->folders[$key])]);
        }

        return $this->error(409, 'path/not_found/');
    }

    /**
     * @param  array<string, mixed>  $args
     */
    private function delete(array $args): mixed
    {
        $key = mb_strtolower((string) $args['path']);
        if (isset($this->files[$key])) {
            if (isset($args['parent_rev']) && $args['parent_rev'] !== $this->files[$key]['rev']) {
                return $this->error(409, 'path_lookup/not_found/');
            }
            $metadata = $this->metadata($this->files[$key]);
            unset($this->files[$key]);
            $this->log[] = ['.tag' => 'deleted', 'path_display' => $metadata['path_display'], 'path_lower' => $key, 'name' => $metadata['name']];

            return Http::response(['metadata' => $metadata]);
        }
        if (isset($this->folders[$key])) {
            foreach (array_keys($this->files) as $file) {
                if (str_starts_with($file, $key.'/')) {
                    unset($this->files[$file]);
                }
            }
            foreach (array_keys($this->folders) as $folder) {
                if ($folder === $key || str_starts_with($folder, $key.'/')) {
                    unset($this->folders[$folder]);
                }
            }
            $this->log[] = ['.tag' => 'deleted', 'path_display' => (string) $args['path'], 'path_lower' => $key, 'name' => basename((string) $args['path'])];

            return Http::response(['metadata' => ['.tag' => 'folder', 'path_lower' => $key]]);
        }

        return $this->error(409, 'path_lookup/not_found/');
    }

    /**
     * @param  array<string, mixed>  $args
     */
    private function move(array $args): mixed
    {
        $from = mb_strtolower((string) $args['from_path']);
        $to = (string) $args['to_path'];
        if (! isset($this->files[$from])) {
            return $this->error(409, 'from_lookup/not_found/');
        }
        if (isset($this->files[mb_strtolower($to)]) || isset($this->folders[mb_strtolower($to)])) {
            return $this->error(409, 'to/conflict/file/');
        }
        $body = $this->files[$from]['body'];
        $this->log[] = ['.tag' => 'deleted', 'path_display' => $this->files[$from]['display'], 'path_lower' => $from, 'name' => basename($from)];
        unset($this->files[$from]);

        return Http::response(['metadata' => $this->metadata($this->store($to, $body))]);
    }

    /**
     * @param  array<string, mixed>  $args
     */
    private function createFolder(array $args): mixed
    {
        $path = (string) $args['path'];
        $key = mb_strtolower($path);
        if (isset($this->folders[$key])) {
            return $this->error(409, 'path/conflict/folder/');
        }
        if (isset($this->files[$key])) {
            return $this->error(409, 'path/conflict/file/');
        }
        $this->addFolders($path);

        return Http::response(['metadata' => ['.tag' => 'folder', 'path_display' => $path, 'path_lower' => $key]]);
    }

    /**
     * @param  array<string, mixed>  $args
     */
    private function listFolder(array $args): mixed
    {
        $root = mb_strtolower((string) $args['path']);
        if ($root !== '' && ! isset($this->folders[$root])) {
            return $this->error(409, 'path/not_found/');
        }
        $entries = [];
        foreach ($this->folders as $key => $display) {
            if ($root === '' || str_starts_with($key, $root.'/')) {
                $entries[] = ['.tag' => 'folder', 'path_display' => $display, 'path_lower' => $key, 'name' => basename($display)];
            }
        }
        foreach ($this->files as $key => $file) {
            if ($root === '' || str_starts_with($key, $root.'/')) {
                $entries[] = $this->metadata($file);
            }
        }
        // Dropbox does not sort; neither does the fake.
        shuffle($entries);
        $limit = $this->pageSize ?? max(1, (int) ($args['limit'] ?? 2000));
        $pages = array_chunk($entries, $limit) ?: [[]];
        $this->pages = $pages;
        $this->pageRoot = $root;

        return $this->page(0);
    }

    private string $pageRoot = '';

    /** @var list<list<array<string, mixed>>> */
    private array $pages = [];

    /**
     * @param  array<string, mixed>  $args
     */
    private function listContinue(array $args): mixed
    {
        $cursor = (string) $args['cursor'];
        if (str_starts_with($cursor, 'page-')) {
            return $this->page((int) substr($cursor, strlen('page-')));
        }
        if ($this->resetCursors) {
            return $this->error(409, 'reset/');
        }
        // c:<log position>:<root>
        [, $position, $root] = explode(':', $cursor, 3) + [null, '0', ''];
        $root = (string) base64_decode((string) $root);
        $entries = [];
        foreach (array_slice($this->log, (int) $position) as $entry) {
            if ($root === '' || str_starts_with((string) $entry['path_lower'], $root.'/') || $entry['path_lower'] === $root) {
                $entries[] = $entry;
            }
        }

        return Http::response(['entries' => $entries, 'cursor' => $this->feedCursor($root), 'has_more' => false]);
    }

    private function feedCursor(string $root): string
    {
        return 'c:'.count($this->log).':'.base64_encode($root);
    }

    private function page(int $index): mixed
    {
        $more = $index + 1 < count($this->pages);

        return Http::response([
            'entries' => $this->pages[$index] ?? [],
            'cursor' => $more ? 'page-'.($index + 1) : $this->feedCursor($this->pageRoot),
            'has_more' => $more,
        ]);
    }

    /**
     * @return array{display: string, body: string, rev: string, modified: string}
     */
    private function store(string $path, string $body): array
    {
        $this->addFolders(dirname($path));

        $file = $this->files[mb_strtolower($path)] = [
            'display' => $path,
            'body' => $body,
            'rev' => sprintf('%012x', ++$this->revCounter),
            'modified' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
        $this->log[] = $this->metadata($file);

        return $file;
    }

    /** Create $path and its parents as folders (Dropbox creates them on upload). */
    private function addFolders(string $path): void
    {
        $parts = array_values(array_filter(explode('/', $path), 'strlen'));
        $current = '';
        foreach ($parts as $part) {
            $current .= '/'.$part;
            $this->folders[mb_strtolower($current)] ??= $current;
        }
    }

    /**
     * @param  array{display: string, body: string, rev: string, modified: string}  $file
     * @return array<string, mixed>
     */
    private function metadata(array $file): array
    {
        return [
            '.tag' => 'file',
            'name' => basename($file['display']),
            'path_display' => $file['display'],
            'path_lower' => mb_strtolower($file['display']),
            'rev' => $file['rev'],
            'size' => strlen($file['body']),
            'server_modified' => $file['modified'],
            'content_hash' => DropboxContentHash::of($file['body']),
            'is_downloadable' => true,
        ];
    }

    private function error(int $status, string $summary): mixed
    {
        return Http::response(['error_summary' => $summary, 'error' => ['.tag' => explode('/', $summary)[0]]], $status);
    }
}
