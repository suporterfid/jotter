<?php

namespace App\Domain\Vault\Store\OAuth;

use App\Models\TenantVaultStore;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Optional part of a provider: `/webhooks/{provider}` (O2, plan §4.4). The
 * payload only says which stores changed; the content always comes from the
 * API with Jotter's own token, in pull().
 */
interface OAuthWebhookReceiver
{
    /** Answer to the provider's verification request (GET or validation POST), or null when $request is not one. */
    public function verification(Request $request): ?Response;

    /**
     * The stores this signed delivery concerns, or null when the signature is
     * missing or wrong. An empty collection is a valid delivery for nobody.
     *
     * @return Collection<int, TenantVaultStore>|null
     */
    public function storesFor(Request $request, OAuthClientCredentials $client): ?Collection;

    /** Bring that store's external changes in, within the limits. */
    public function pull(TenantVaultStore $store, int $maxFiles, float $deadline): void;
}
