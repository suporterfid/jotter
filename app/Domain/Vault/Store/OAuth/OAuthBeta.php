<?php

namespace App\Domain\Vault\Store\OAuth;

use App\Models\Tenant;

/**
 * Gradual launch of a cloud-drive provider (#530, plan §10):
 * `JOTTER_DROPBOX_BETA_TENANTS` lists the tenant ids or slugs that may connect
 * a new store. Empty list = every tenant. A store already connected keeps
 * working and may still be reconnected, so taking a tenant off the list never
 * breaks a workspace that lives there.
 */
final class OAuthBeta
{
    public static function allows(string $provider, ?Tenant $tenant): bool
    {
        if ($tenant === null) {
            return false;
        }
        $beta = (array) config("jotter.oauth_vaults.beta_tenants.{$provider}", []);
        if ($beta === []) {
            return true;
        }

        return in_array((string) $tenant->id, $beta, true) || in_array((string) $tenant->slug, $beta, true);
    }
}
