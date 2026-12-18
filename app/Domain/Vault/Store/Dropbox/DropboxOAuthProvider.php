<?php

namespace App\Domain\Vault\Store\Dropbox;

use App\Domain\Vault\Store\OAuth\OAuthAccount;
use App\Domain\Vault\Store\OAuth\OAuthClientCredentials;
use App\Domain\Vault\Store\OAuth\OAuthError;
use App\Domain\Vault\Store\OAuth\OAuthProvider;
use App\Domain\Vault\Store\OAuth\OAuthTokens;
use App\Domain\Vault\Store\OAuth\OAuthWebhookReceiver;
use App\Models\TenantVaultStore;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Dropbox as an OAuth vault provider (#526, plan §5.1, decision O4/O5).
 *
 * - The operator's app uses the **App folder** permission type, so Jotter
 *   sees only `/Apps/<app name>/` of the account, never the rest of it.
 * - `token_access_type=offline` asks for a refresh token; access tokens are
 *   short-lived. PKCE S256 is sent with the client secret.
 * - The read-only probe at connect time is `users/get_current_account` plus a
 *   one-entry `files/list_folder` of the app folder (checks the file scopes).
 *
 * - Webhook (#528, plan §5.4): `GET /webhooks/dropbox?challenge=…` echoes the
 *   challenge as text/plain; a `POST` is signed with `X-Dropbox-Signature`
 *   (HMAC-SHA256 of the body with the app secret) and only lists account ids;
 *   the changes are always read with Jotter's own token (DropboxSync).
 *
 * Endpoints are fixed here (overridable only by the operator's config, for
 * tests), never by a tenant.
 */
class DropboxOAuthProvider implements OAuthProvider, OAuthWebhookReceiver
{
    public const NAME = 'dropbox';

    /** Least access: app-folder files, their metadata, and who the account is. */
    public const SCOPES = ['account_info.read', 'files.metadata.read', 'files.content.read', 'files.content.write'];

    public function name(): string
    {
        return self::NAME;
    }

    public function label(): string
    {
        return 'Dropbox';
    }

    public function driver(): string
    {
        return self::NAME;
    }

    public function authorizeUrl(OAuthClientCredentials $client, string $redirectUri, string $state, string $codeChallenge): string
    {
        return $this->webUrl().'/oauth2/authorize?'.http_build_query([
            'client_id' => $client->clientId,
            'response_type' => 'code',
            'redirect_uri' => $redirectUri,
            'state' => $state,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
            'token_access_type' => 'offline',
            'scope' => implode(' ', self::SCOPES),
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function exchangeCode(OAuthClientCredentials $client, string $redirectUri, string $code, string $codeVerifier): OAuthTokens
    {
        return $this->token($client, [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'code_verifier' => $codeVerifier,
        ]);
    }

    public function refresh(OAuthClientCredentials $client, string $refreshToken): OAuthTokens
    {
        // Dropbox does not rotate refresh tokens: the answer has none.
        return $this->token($client, ['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken]);
    }

    public function revoke(OAuthClientCredentials $client, string $accessToken): void
    {
        $this->rpc($accessToken, 'auth/token/revoke');
    }

    public function account(string $accessToken): OAuthAccount
    {
        $account = $this->rpc($accessToken, 'users/get_current_account');
        // Probe: the file scopes work on the app folder. Read-only, one entry.
        $this->rpc($accessToken, 'files/list_folder', ['path' => '', 'limit' => 1, 'recursive' => false]);

        $id = (string) ($account['account_id'] ?? '');
        if ($id === '') {
            throw new OAuthError('account_id missing from users/get_current_account');
        }

        return new OAuthAccount(
            $id,
            (string) ($account['name']['display_name'] ?? ($account['email'] ?? $id)),
            isset($account['email']) ? (string) $account['email'] : null,
        );
    }

    public function storeSettings(OAuthAccount $account): array
    {
        return array_filter([
            'account_id' => $account->id,
            'account_name' => $account->name,
            'account_email' => $account->email,
        ], static fn ($value): bool => $value !== null && $value !== '');
    }

    public function verification(Request $request): ?HttpResponse
    {
        if (! $request->isMethod('GET')) {
            return null;
        }
        $challenge = $request->query('challenge');
        if (! is_string($challenge) || $challenge === '' || strlen($challenge) > 512) {
            return null;
        }

        return response($challenge, 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function storesFor(Request $request, OAuthClientCredentials $client): ?Collection
    {
        $secret = $client->webhookSecret !== null && $client->webhookSecret !== '' ? $client->webhookSecret : $client->clientSecret;
        $signature = strtolower(trim((string) $request->header('X-Dropbox-Signature', '')));
        if ($secret === '' || $signature === '' || ! hash_equals(hash_hmac('sha256', $request->getContent(), $secret), $signature)) {
            return null;
        }

        $payload = json_decode($request->getContent(), true);
        $accounts = is_array($payload) ? (array) ($payload['list_folder']['accounts'] ?? []) : [];
        $accounts = array_values(array_filter($accounts, 'is_string'));
        if ($accounts === []) {
            return collect();
        }

        return TenantVaultStore::query()->where('driver', self::NAME)->orderBy('id')->get()
            ->filter(fn (TenantVaultStore $store): bool => in_array((string) ($store->settings['account_id'] ?? ''), $accounts, true))
            ->values();
    }

    public function pull(TenantVaultStore $store, int $maxFiles, float $deadline): void
    {
        app(DropboxSync::class)->pull($store, $maxFiles, $deadline);
    }

    /**
     * @param  array<string, string>  $form
     */
    private function token(OAuthClientCredentials $client, array $form): OAuthTokens
    {
        try {
            $response = $this->http()->asForm()
                ->post($this->apiUrl().'/oauth2/token', $form + ['client_id' => $client->clientId, 'client_secret' => $client->clientSecret]);
        } catch (ConnectionException $exception) {
            throw new OAuthError('Dropbox could not be reached: '.$exception->getMessage());
        }

        if (! $response->successful()) {
            $error = (string) ($response->json('error') ?? 'http_'.$response->status());
            // invalid_grant: the refresh token was revoked or expired; the user must reconnect.
            throw new OAuthError($error, $response->status(), grantRevoked: $error === 'invalid_grant');
        }

        $access = (string) $response->json('access_token', '');
        if ($access === '') {
            throw new OAuthError('access_token missing from /oauth2/token', $response->status());
        }
        $refresh = $response->json('refresh_token');

        return new OAuthTokens($access, max(60, (int) $response->json('expires_in', 14400)), is_string($refresh) && $refresh !== '' ? $refresh : null);
    }

    /**
     * A Dropbox RPC call (`POST /2/<route>`, JSON in and out).
     *
     * @param  array<string, mixed>|null  $arguments  null = no arguments
     * @return array<string, mixed>
     */
    private function rpc(string $accessToken, string $route, ?array $arguments = null): array
    {
        try {
            $response = $this->http()->withToken($accessToken)
                ->withBody($arguments === null ? 'null' : (string) json_encode($arguments), 'application/json')
                ->post($this->apiUrl().'/2/'.$route);
        } catch (ConnectionException $exception) {
            throw new OAuthError('Dropbox could not be reached: '.$exception->getMessage());
        }

        if (! $response->successful()) {
            throw new OAuthError($route.': '.self::errorSummary($response), $response->status(), grantRevoked: $response->status() === 401);
        }

        $json = $response->json();

        return is_array($json) ? $json : [];
    }

    private static function errorSummary(Response $response): string
    {
        $summary = $response->json('error_summary');

        return is_string($summary) && $summary !== '' ? mb_substr($summary, 0, 200) : 'HTTP '.$response->status();
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()
            ->connectTimeout(max(1, (int) config('jotter.oauth_vaults.connect_timeout', 3)))
            ->timeout(max(1, (int) config('jotter.oauth_vaults.timeout', 10)));
    }

    private function apiUrl(): string
    {
        return rtrim((string) config('jotter.dropbox.api_url', 'https://api.dropboxapi.com'), '/');
    }

    private function webUrl(): string
    {
        return rtrim((string) config('jotter.dropbox.web_url', 'https://www.dropbox.com'), '/');
    }
}
