<?php

namespace App\Http\Controllers;

use App\Domain\Audit\AuditEvent;
use App\Domain\Audit\AuditRecorder;
use App\Domain\Vault\Store\OAuth\OAuthAppCredentials;
use App\Domain\Vault\Store\OAuth\OAuthBeta;
use App\Domain\Vault\Store\OAuth\OAuthConnector;
use App\Domain\Vault\Store\OAuth\OAuthConnectRefused;
use App\Domain\Vault\Store\OAuth\OAuthError;
use App\Domain\Vault\Store\OAuth\OAuthProvider;
use App\Domain\Vault\Store\OAuth\OAuthProviders;
use App\Domain\Vault\Store\TenantStorageAccess;
use App\Models\OAuthAppRegistration;
use App\Models\Tenant;
use App\Models\TenantVaultStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Connecting a tenant to a cloud drive over OAuth (#525, plan §4).
 *
 * Instance administrator: the operator's app per provider (O1), saved here
 * or set in `.env`. Tenant admin: Connect → provider → `/api/oauth/{provider}/callback`
 * → back to Administration → Storage; Reconnect for a store waiting for it;
 * Disconnect revokes the token. A provider whose driver is off answers 404.
 */
final class OAuthVaultConnectController extends Controller
{
    public function __construct(
        private readonly TenantStorageAccess $access = new TenantStorageAccess,
        private readonly AuditRecorder $audit = new AuditRecorder,
    ) {}

    /** Administration → Storage → provider apps: where each comes from. Never a secret. */
    public function apps(Request $request): JsonResponse
    {
        $this->authorizeInstanceAdmin($request);
        $apps = app(OAuthAppCredentials::class);

        return response()->json(['data' => array_map(function (OAuthProvider $provider) use ($apps): array {
            $client = $apps->for($provider->name());
            $row = $apps->registration($provider->name());

            return [
                'provider' => $provider->name(),
                'label' => $provider->label(),
                'source' => $client?->source,
                'client_id' => $client?->clientId,
                'webhook_secret_set' => $client?->webhookSecret !== null,
                'registered_at' => $row?->created_at?->toIso8601String(),
                'redirect_uri' => OAuthAppCredentials::redirectUri($provider->name()),
                'webhook_url' => OAuthAppCredentials::webhookUrl($provider->name()),
            ];
        }, app(OAuthProviders::class)->allEnabled())]);
    }

    public function saveApp(Request $request, string $provider): JsonResponse
    {
        $this->authorizeInstanceAdmin($request);
        $resolved = $this->provider($provider);
        if (app(OAuthAppCredentials::class)->source($resolved->name()) === \App\Domain\Vault\Store\OAuth\OAuthClientCredentials::SOURCE_ENV) {
            return response()->json(['message' => __('messages.oauth_app_set_in_env')], 409);
        }

        $validated = $request->validate([
            'client_id' => ['required', 'string', 'max:255'],
            'client_secret' => ['required', 'string', 'max:1000'],
            'webhook_secret' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);
        OAuthAppRegistration::query()->updateOrCreate(['provider' => $resolved->name()], [
            'client_id' => trim($validated['client_id']),
            'client_secret' => $validated['client_secret'],
            'webhook_secret' => ($validated['webhook_secret'] ?? '') === '' ? null : $validated['webhook_secret'],
            'created_by' => $this->actorId($request),
        ]);
        $this->audit->record(AuditEvent::OAUTH_APP_REGISTERED, null, null, $this->actorId($request), [
            'provider' => $resolved->name(),
            'client_id' => trim($validated['client_id']),
        ]);

        return response()->json(['data' => ['provider' => $resolved->name(), 'source' => 'database']]);
    }

    /** Stores keep their tokens, but cannot refresh them until an app is set again. */
    public function forgetApp(Request $request, string $provider): JsonResponse
    {
        $this->authorizeInstanceAdmin($request);
        $resolved = $this->provider($provider);
        $deleted = OAuthAppRegistration::query()->where('provider', $resolved->name())->delete();
        if ($deleted === 0) {
            return response()->json(['message' => __('messages.oauth_app_not_registered_here')], 409);
        }
        $this->audit->record(AuditEvent::OAUTH_APP_FORGOTTEN, null, null, $this->actorId($request), ['provider' => $resolved->name()]);

        return response()->json(['data' => ['provider' => $resolved->name(), 'source' => app(OAuthAppCredentials::class)->source($resolved->name())]]);
    }

    /** Connect (or Reconnect with `vault_store_id`): the URL the browser opens. */
    public function connect(Request $request, Tenant $tenant, string $provider, OAuthConnector $connector): JsonResponse
    {
        $this->access->authorize($request, $tenant);
        $resolved = $this->provider($provider);
        $validated = $request->validate(['vault_store_id' => ['sometimes', 'nullable', 'integer']]);

        $store = null;
        if (! empty($validated['vault_store_id'])) {
            $store = TenantVaultStore::query()->where('tenant_id', $tenant->id)->where('driver', $resolved->driver())->find($validated['vault_store_id']);
            if ($store === null) {
                abort(404);
            }
        } elseif (! OAuthBeta::allows($resolved->name(), $tenant)) {
            return response()->json(['message' => __('messages.oauth_connect.not_in_beta', ['provider' => $resolved->label()])], 403);
        }

        try {
            $url = $connector->begin($resolved, $tenant, $this->actorId($request), $store);
        } catch (OAuthConnectRefused $refused) {
            return response()->json(['message' => __('messages.oauth_connect.'.$refused->reason)], 422);
        }

        return response()->json(['data' => ['url' => $url, 'expires_in' => OAuthConnector::STATE_MINUTES * 60]]);
    }

    /** Where the provider sends the admin's browser back. Always ends on the Storage page. */
    public function callback(Request $request, string $provider, OAuthConnector $connector): RedirectResponse
    {
        $resolved = $this->provider($provider);
        $state = (string) $request->query('state', '');
        // `error=access_denied` and friends: the admin said no, or the provider refused.
        $code = $request->query('error') !== null ? '' : (string) $request->query('code', '');

        try {
            $store = $connector->complete($resolved, $state, $code, $this->actorId($request), (bool) config('jotter.auth_bypass', false));
        } catch (OAuthConnectRefused $refused) {
            return $this->backToStorage($resolved, $refused->reason, $refused->tenantId);
        } catch (OAuthError $error) {
            Log::warning('OAuth vault connection failed', ['provider' => $resolved->name(), 'status' => $error->status, 'error' => $error->getMessage()]);

            return $this->backToStorage($resolved, 'exchange_failed');
        }

        return $this->backToStorage($resolved, 'connected', (int) $store->tenant_id, (int) $store->id);
    }

    public function disconnect(Request $request, TenantVaultStore $vaultStore, OAuthConnector $connector): JsonResponse
    {
        $this->access->authorize($request, $vaultStore->tenant);
        $provider = app(OAuthProviders::class)->forDriver((string) $vaultStore->driver);
        if ($provider === null || app(OAuthProviders::class)->enabled($provider->name()) === null) {
            abort(404);
        }

        $connector->disconnect($provider, $vaultStore, $this->actorId($request));

        return response()->json(['data' => $vaultStore->fresh()?->toApiArray()]);
    }

    private function provider(string $name): OAuthProvider
    {
        $provider = app(OAuthProviders::class)->enabled($name);
        if ($provider === null) {
            abort(404);
        }

        return $provider;
    }

    private function backToStorage(OAuthProvider $provider, string $result, ?int $tenantId = null, ?int $storeId = null): RedirectResponse
    {
        $query = ['oauth' => $provider->name(), 'result' => $result];
        if ($tenantId !== null) {
            $query['tenant'] = $tenantId;
        }
        if ($storeId !== null) {
            $query['store'] = $storeId;
        }

        return redirect('/admin/storage?'.http_build_query($query));
    }

    private function authorizeInstanceAdmin(Request $request): void
    {
        if (app(OAuthProviders::class)->allEnabled() === []) {
            abort(404);
        }
        if (config('jotter.auth_bypass', false)) {
            return;
        }
        $subject = $this->access->subject($request);
        if ($subject === null) {
            abort(401);
        }
        if (! $subject->isAdmin) {
            abort(403);
        }
    }

    private function actorId(Request $request): ?string
    {
        return $this->access->subject($request)?->subjectId;
    }
}
