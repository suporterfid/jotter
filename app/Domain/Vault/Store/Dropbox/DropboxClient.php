<?php

namespace App\Domain\Vault\Store\Dropbox;

use App\Domain\Vault\Store\OAuth\OAuthTokenManager;
use App\Domain\Vault\Store\StoreUnavailable;
use App\Domain\Vault\Store\WorkspaceStorageReadOnly;
use App\Models\TenantVaultStore;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * HTTP client of one Dropbox store (#527, plan §5.2).
 *
 * - RPC routes (`POST api/2/<route>`, JSON) and content routes
 *   (`POST content/2/<route>`, arguments in `Dropbox-API-Arg`).
 * - Access token from OAuthTokenManager; an expired one is dropped and the
 *   call retried once, a refused one turns the store `reauth_required`.
 * - Rate limits (`429`, `503`, `too_many_write_operations`): up to 3 attempts
 *   within 5 seconds, honouring `Retry-After`; then StoreUnavailable (503).
 * - Network errors and 5xx: StoreUnavailable. Endpoint errors (409):
 *   DropboxApiError, for the store to map (conflict, not found).
 */
class DropboxClient
{
    public const MAX_ATTEMPTS = 3;

    public const RETRY_BUDGET_MS = 5000;

    /** @var Closure(int): void sleeps for the given milliseconds */
    private Closure $sleep;

    public function __construct(
        private readonly TenantVaultStore $record,
        private readonly OAuthTokenManager $tokens,
        ?Closure $sleep = null,
    ) {
        $this->sleep = $sleep ?? static function (int $ms): void {
            usleep($ms * 1000);
        };
    }

    public function record(): TenantVaultStore
    {
        return $this->record;
    }

    /**
     * @param  array<string, mixed>|null  $args
     * @return array<string, mixed>
     */
    public function rpc(string $route, ?array $args = null): array
    {
        $response = $this->send(fn (PendingRequest $http): Response => $http
            ->withBody($args === null ? 'null' : (string) json_encode($args, JSON_UNESCAPED_SLASHES), 'application/json')
            ->post($this->apiUrl().'/2/'.$route));

        return (array) ($response->json() ?? []);
    }

    /**
     * `files/upload`: the file's metadata.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function upload(array $args, string $contents): array
    {
        $response = $this->send(fn (PendingRequest $http): Response => $http
            ->withHeaders(['Dropbox-API-Arg' => self::headerArg($args)])
            ->withBody($contents, 'application/octet-stream')
            ->post($this->contentUrl().'/2/files/upload'));

        return (array) ($response->json() ?? []);
    }

    /**
     * `files/download`: the bytes and the metadata from `Dropbox-API-Result`.
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    public function download(string $path): array
    {
        $response = $this->send(fn (PendingRequest $http): Response => $http
            ->withHeaders(['Dropbox-API-Arg' => self::headerArg(['path' => $path])])
            ->withBody('', 'application/octet-stream')
            ->post($this->contentUrl().'/2/files/download'));

        $metadata = json_decode((string) $response->header('Dropbox-API-Result'), true);

        return [$response->body(), is_array($metadata) ? $metadata : []];
    }

    /**
     * Header arguments must be ASCII: json_encode escapes non-ASCII as \uXXXX;
     * DEL (0x7F) is escaped by hand, as the Dropbox docs ask.
     *
     * @param  array<string, mixed>  $args
     */
    public static function headerArg(array $args): string
    {
        return str_replace("\x7f", '\\u007f', (string) json_encode($args, JSON_UNESCAPED_SLASHES));
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     */
    private function send(callable $call): Response
    {
        $started = hrtime(true);
        $refreshedToken = false;

        for ($attempt = 1; ; $attempt++) {
            try {
                $response = $call($this->http($this->tokens->accessToken($this->record)));
            } catch (ConnectionException $exception) {
                throw new StoreUnavailable(__('messages.vault_store_unavailable').' (Dropbox: '.mb_substr($exception->getMessage(), 0, 200).')', 0, $exception);
            }

            if ($response->successful()) {
                return $response;
            }

            $status = $response->status();
            $summary = self::summary($response);

            if ($status === 401) {
                if (str_starts_with($summary, 'expired_access_token') && ! $refreshedToken) {
                    $refreshedToken = true;
                    $this->tokens->forget($this->record);
                    $attempt--;

                    continue;
                }
                $this->tokens->markReauthRequired($this->record, 'Dropbox refused the access token ('.mb_substr($summary, 0, 120).').');

                throw new WorkspaceStorageReadOnly((int) $this->record->id, '', 'messages.vault_store_reauth_required');
            }

            if (self::rateLimited($status, $summary)) {
                $elapsedMs = (int) ((hrtime(true) - $started) / 1_000_000);
                $waitMs = self::retryAfterMs($response, $attempt);
                if ($attempt < self::MAX_ATTEMPTS && $elapsedMs + $waitMs <= self::RETRY_BUDGET_MS) {
                    ($this->sleep)($waitMs);

                    continue;
                }

                throw new StoreUnavailable(__('messages.vault_store_unavailable').' (Dropbox rate limit: '.($summary !== '' ? mb_substr($summary, 0, 120) : 'HTTP '.$status).')');
            }

            if ($status === 409) {
                $error = $response->json('error');

                throw new DropboxApiError($summary, is_array($error) ? $error : []);
            }

            if ($status >= 500 || $status === 403) {
                throw new StoreUnavailable(__('messages.vault_store_unavailable').' (Dropbox HTTP '.$status.($summary !== '' ? ' '.mb_substr($summary, 0, 120) : '').')');
            }

            // 400: a request Jotter built wrong. Never retried, never shown with the token.
            throw new \RuntimeException('Dropbox HTTP '.$status.': '.mb_substr($summary !== '' ? $summary : $response->body(), 0, 200));
        }
    }

    private static function rateLimited(int $status, string $summary): bool
    {
        return $status === 429 || $status === 503
            || ($status === 409 && (str_contains($summary, 'too_many_write_operations') || str_contains($summary, 'too_many_requests')));
    }

    private static function retryAfterMs(Response $response, int $attempt): int
    {
        $header = trim((string) $response->header('Retry-After'));
        if ($header !== '' && is_numeric($header)) {
            return max(0, (int) round((float) $header * 1000));
        }
        $retry = $response->json('error.retry_after');
        if (is_numeric($retry)) {
            return max(0, (int) $retry * 1000);
        }

        // No hint: 500 ms, then 1 s.
        return 500 * $attempt;
    }

    private static function summary(Response $response): string
    {
        $summary = $response->json('error_summary');
        if (is_string($summary)) {
            return $summary;
        }
        $error = $response->json('error');

        return is_string($error) ? $error : '';
    }

    private function http(string $token): PendingRequest
    {
        return Http::withToken($token)
            ->connectTimeout((int) config('jotter.oauth_vaults.connect_timeout', 3))
            ->timeout((int) config('jotter.oauth_vaults.timeout', 10))
            ->withoutRedirecting();
    }

    private function apiUrl(): string
    {
        return rtrim((string) config('jotter.dropbox.api_url', 'https://api.dropboxapi.com'), '/');
    }

    private function contentUrl(): string
    {
        return rtrim((string) config('jotter.dropbox.content_url', 'https://content.dropboxapi.com'), '/');
    }
}
