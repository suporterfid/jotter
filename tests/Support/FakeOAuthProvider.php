<?php

namespace Tests\Support;

use App\Domain\Vault\Store\OAuth\OAuthAccount;
use App\Domain\Vault\Store\OAuth\OAuthClientCredentials;
use App\Domain\Vault\Store\OAuth\OAuthError;
use App\Domain\Vault\Store\OAuth\OAuthProvider;
use App\Domain\Vault\Store\OAuth\OAuthTokens;
use App\Domain\Vault\Store\OAuth\OAuthWebhookReceiver;
use App\Models\TenantVaultStore;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\Response;

/**
 * An in-memory OAuth cloud drive for the common base (#525): codes, tokens,
 * refresh (optionally rotating or revoked), revocation and a signed webhook
 * in the Dropbox style (HMAC-SHA256 of the body with the webhook secret,
 * payload `{"accounts": [...]}`).
 */
final class FakeOAuthProvider implements OAuthProvider, OAuthWebhookReceiver
{
    /** @var array<string, array{account: string, verifier_challenge: string}> */
    public array $codes = [];

    /** @var array<string, string> refresh token => account id */
    public array $refreshTokens = [];

    /** @var array<string, string> access token => account id */
    public array $accessTokens = [];

    /** @var list<string> */
    public array $revoked = [];

    /** @var list<int> */
    public array $pulled = [];

    public int $refreshCalls = 0;

    public bool $rotate = false;

    public bool $grantRevoked = false;

    public bool $offline = true;

    public ?string $lastAuthorizeUrl = null;

    public function name(): string
    {
        return 'testdrive';
    }

    public function label(): string
    {
        return 'Test Drive';
    }

    public function driver(): string
    {
        return 'testdrive';
    }

    public function authorizeUrl(OAuthClientCredentials $client, string $redirectUri, string $state, string $codeChallenge): string
    {
        return $this->lastAuthorizeUrl = 'https://drive.test/oauth/authorize?'.http_build_query([
            'client_id' => $client->clientId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'state' => $state,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
            'token_access_type' => 'offline',
        ]);
    }

    /** What the provider does when the user clicks Allow. */
    public function authorize(string $account, string $codeChallenge): string
    {
        $code = 'code-'.bin2hex(random_bytes(6));
        $this->codes[$code] = ['account' => $account, 'verifier_challenge' => $codeChallenge];

        return $code;
    }

    public function exchangeCode(OAuthClientCredentials $client, string $redirectUri, string $code, string $codeVerifier): OAuthTokens
    {
        $grant = $this->codes[$code] ?? null;
        unset($this->codes[$code]);
        if ($grant === null || $client->clientSecret !== 'test-secret') {
            throw new OAuthError('invalid_grant', 400);
        }
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');
        if (! hash_equals($grant['verifier_challenge'], $challenge)) {
            throw new OAuthError('invalid_grant: PKCE', 400);
        }

        return $this->issue($grant['account'], withRefresh: $this->offline);
    }

    public function refresh(OAuthClientCredentials $client, string $refreshToken): OAuthTokens
    {
        $this->refreshCalls++;
        $account = $this->refreshTokens[$refreshToken] ?? null;
        if ($this->grantRevoked || $account === null) {
            throw new OAuthError('invalid_grant', 400, grantRevoked: true);
        }
        if ($this->rotate) {
            unset($this->refreshTokens[$refreshToken]);
        }

        return $this->issue($account, withRefresh: $this->rotate);
    }

    public function revoke(OAuthClientCredentials $client, string $accessToken): void
    {
        $this->revoked[] = $accessToken;
        unset($this->accessTokens[$accessToken]);
    }

    public function account(string $accessToken): OAuthAccount
    {
        $account = $this->accessTokens[$accessToken] ?? null;
        if ($account === null) {
            throw new OAuthError('invalid_access_token', 401);
        }

        return new OAuthAccount($account, 'Account '.$account, $account.'@drive.test');
    }

    public function storeSettings(OAuthAccount $account): array
    {
        return ['account_id' => $account->id, 'account_name' => $account->name];
    }

    public function verification(Request $request): ?Response
    {
        if ($request->isMethod('GET') && $request->query('challenge') !== null) {
            return response((string) $request->query('challenge'), 200, ['Content-Type' => 'text/plain', 'X-Content-Type-Options' => 'nosniff']);
        }

        return null;
    }

    public function storesFor(Request $request, OAuthClientCredentials $client): ?Collection
    {
        $expected = hash_hmac('sha256', $request->getContent(), (string) $client->webhookSecret);
        if ($client->webhookSecret === null || ! hash_equals($expected, (string) $request->header('X-Test-Signature', ''))) {
            return null;
        }
        $accounts = (array) (json_decode($request->getContent(), true)['accounts'] ?? []);

        return TenantVaultStore::query()->where('driver', $this->driver())->get()
            ->filter(fn (TenantVaultStore $store): bool => in_array($store->settings['account_id'] ?? null, $accounts, true))->values();
    }

    public function pull(TenantVaultStore $store, int $maxFiles, float $deadline): void
    {
        $this->pulled[] = (int) $store->id;
    }

    private function issue(string $account, bool $withRefresh): OAuthTokens
    {
        $access = 'at-'.bin2hex(random_bytes(6));
        $this->accessTokens[$access] = $account;
        $refresh = null;
        if ($withRefresh) {
            $refresh = 'rt-'.bin2hex(random_bytes(6));
            $this->refreshTokens[$refresh] = $account;
        }

        return new OAuthTokens($access, 14400, $refresh);
    }
}
