<?php

namespace Tests\Support;

use App\Domain\Vault\Store\OAuth\OAuthProviders;

/** Registers FakeOAuthProvider and turns its driver on (#525). */
trait InteractsWithFakeOAuthProvider
{
    protected FakeOAuthProvider $drive;

    protected function setUpFakeOAuthProvider(bool $app = true): void
    {
        $this->drive = new FakeOAuthProvider;
        app(OAuthProviders::class)->register($this->drive);
        config(['jotter.vault_stores.drivers' => ['local', 'testdrive']]);
        if ($app) {
            config(['jotter.oauth_vaults.apps.testdrive' => [
                'client_id' => 'test-client',
                'client_secret' => 'test-secret',
                'webhook_secret' => 'hook-secret',
            ]]);
        }
    }

    /** Follow a Connect URL as the provider would after the user clicks Allow. */
    protected function allow(string $authorizeUrl, string $account = 'acct-1'): string
    {
        parse_str((string) parse_url($authorizeUrl, PHP_URL_QUERY), $query);
        $code = $this->drive->authorize($account, (string) $query['code_challenge']);

        return '/api/oauth/testdrive/callback?'.http_build_query(['code' => $code, 'state' => $query['state']]);
    }
}
