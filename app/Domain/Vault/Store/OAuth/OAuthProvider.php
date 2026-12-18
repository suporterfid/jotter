<?php

namespace App\Domain\Vault\Store\OAuth;

/**
 * One cloud drive Jotter connects to as an OAuth client (decision "Cloud-drive
 * vault stores over OAuth", O2). The common base (#525) owns the flow, the
 * state, PKCE, token storage and refresh; a provider only knows its own URLs
 * and payloads. Endpoints are fixed in code, never taken from tenant input.
 */
interface OAuthProvider
{
    /** Route and registration key: `dropbox`, `microsoft`, `google`. */
    public function name(): string;

    /** Display name for screens and store names. */
    public function label(): string;

    /** The `vault_stores.driver` of the stores this provider creates. */
    public function driver(): string;

    /**
     * Where the admin's browser goes to authorize. Must carry $state and the
     * PKCE S256 $codeChallenge, and ask for a refresh token (offline access).
     */
    public function authorizeUrl(OAuthClientCredentials $client, string $redirectUri, string $state, string $codeChallenge): string;

    /** @throws OAuthError */
    public function exchangeCode(OAuthClientCredentials $client, string $redirectUri, string $code, string $codeVerifier): OAuthTokens;

    /**
     * A new access token. Providers that rotate refresh tokens return the new
     * one in OAuthTokens::$refreshToken; the base stores it.
     *
     * @throws OAuthError ($grantRevoked = true when the user or provider revoked access)
     */
    public function refresh(OAuthClientCredentials $client, string $refreshToken): OAuthTokens;

    /** Best effort: a failure here never blocks a disconnect. */
    public function revoke(OAuthClientCredentials $client, string $accessToken): void;

    /** @throws OAuthError */
    public function account(string $accessToken): OAuthAccount;

    /**
     * `vault_stores.settings` for a store of this account.
     *
     * @return array<string, mixed>
     */
    public function storeSettings(OAuthAccount $account): array;
}
