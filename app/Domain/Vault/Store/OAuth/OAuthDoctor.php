<?php

namespace App\Domain\Vault\Store\OAuth;

use App\Domain\Health\DoctorCheck;
use App\Models\TenantVaultStore;
use Illuminate\Support\Facades\Schema;

/**
 * `jotter:doctor` for OAuth stores (plan §4.5): every enabled provider has an
 * app, the callback is HTTPS, and no store is waiting for Reconnect.
 */
class OAuthDoctor
{
    public function check(bool $databaseReachable): DoctorCheck
    {
        $label = 'OAuth vault stores';
        $providers = app(OAuthProviders::class)->allEnabled();
        if ($providers === []) {
            return DoctorCheck::pass('oauth_vault', $label, false, 'No OAuth vault driver on (JOTTER_VAULT_DRIVERS).');
        }

        $apps = app(OAuthAppCredentials::class);
        $problems = [];
        $details = ['providers' => []];
        foreach ($providers as $provider) {
            $redirect = OAuthAppCredentials::redirectUri($provider->name());
            $source = $apps->source($provider->name());
            $details['providers'][] = ['name' => $provider->name(), 'app' => $source, 'redirect_uri' => $redirect];
            if ($source === null) {
                $problems[] = $provider->label().': no OAuth app registered (Administration → Storage, or .env)';
            }
            if (! str_starts_with($redirect, 'https://')) {
                $problems[] = $provider->label().": the callback {$redirect} is not HTTPS (set APP_URL); providers refuse it";
            }
        }

        if ($databaseReachable && Schema::hasTable('vault_stores')) {
            $drivers = array_map(static fn (OAuthProvider $p): string => $p->driver(), $providers);
            $waiting = TenantVaultStore::query()->whereIn('driver', $drivers)
                ->where('status', TenantVaultStore::STATUS_REAUTH_REQUIRED)->orderBy('id')->get(['id', 'name', 'last_error']);
            foreach ($waiting as $store) {
                $problems[] = "{$store->name}: needs Reconnect ({$store->last_error}); its workspaces are read-only";
            }
            $details['reauth_required'] = $waiting->pluck('id')->all();
        }

        return $problems === []
            ? DoctorCheck::pass('oauth_vault', $label, false, count($providers).' OAuth provider(s) ready.', $details)
            : DoctorCheck::fail('oauth_vault', $label, false, implode('; ', $problems), $details);
    }
}
