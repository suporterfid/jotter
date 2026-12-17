<?php

namespace App\Domain\Vault\Store\OAuth;

use App\Models\OAuthAppRegistration;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\QueryException;

/**
 * The operator's app at a provider (O1): `.env`
 * (`JOTTER_<PROVIDER>_CLIENT_ID` / `_CLIENT_SECRET` / `_WEBHOOK_SECRET`, read
 * through `config('jotter.oauth_vaults.apps')`) wins; otherwise the row an
 * instance administrator saved from Administration → Storage.
 */
class OAuthAppCredentials
{
    public function for(string $provider): ?OAuthClientCredentials
    {
        $env = (array) config('jotter.oauth_vaults.apps.'.$provider, []);
        $id = trim((string) ($env['client_id'] ?? ''));
        $secret = (string) ($env['client_secret'] ?? '');
        if ($id !== '' && $secret !== '') {
            $webhook = (string) ($env['webhook_secret'] ?? '');

            return new OAuthClientCredentials($id, $secret, $webhook === '' ? null : $webhook, OAuthClientCredentials::SOURCE_ENV);
        }

        $row = $this->registration($provider);
        if ($row === null) {
            return null;
        }
        try {
            $secret = (string) $row->client_secret;
            $webhook = $row->webhook_secret;
        } catch (DecryptException) {
            return null;
        }

        return new OAuthClientCredentials((string) $row->client_id, $secret, $webhook === null || $webhook === '' ? null : (string) $webhook, OAuthClientCredentials::SOURCE_DATABASE);
    }

    public function source(string $provider): ?string
    {
        return $this->for($provider)?->source;
    }

    public function registration(string $provider): ?OAuthAppRegistration
    {
        try {
            return OAuthAppRegistration::query()->where('provider', $provider)->first();
        } catch (QueryException) {
            // Missing table: the doctor still runs before migrations.
            return null;
        }
    }

    /** Where the provider sends the admin back; registered with the provider. */
    public static function redirectUri(string $provider): string
    {
        return url('/api/oauth/'.rawurlencode($provider).'/callback');
    }

    public static function webhookUrl(string $provider): string
    {
        return url('/webhooks/'.rawurlencode($provider));
    }
}
