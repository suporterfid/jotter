<?php

namespace App\Http\Controllers;

use App\Domain\Vault\Store\OAuth\OAuthAppCredentials;
use App\Domain\Vault\Store\OAuth\OAuthProviders;
use App\Domain\Vault\Store\OAuth\OAuthWebhookReceiver;
use App\Models\TenantVaultStore;
use App\Models\VaultSyncState;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `GET|POST /webhooks/{provider}` for OAuth stores (#525, plan §4.4, O2/O7).
 * No session, cookies or CSRF; body ≤ 1 MB; authenticated by the provider's
 * signature only (checked by the provider's receiver).
 *
 * The affected stores are marked `pull_pending` at once, the answer goes out,
 * and their pull runs after the response within a time and file budget.
 * What is left, `vault:pull --pending` finishes from the cron. Stores waiting
 * for Reconnect are skipped: they have no token to pull with.
 */
final class OAuthVaultWebhookController extends Controller
{
    private const MAX_BODY_BYTES = 1024 * 1024;

    public function __invoke(Request $request, string $provider): Response
    {
        $resolved = app(OAuthProviders::class)->enabled($provider);
        if (! $resolved instanceof OAuthWebhookReceiver) {
            return response()->json(['message' => __('messages.oauth_webhook.not_found')], 404);
        }
        if (strlen($request->getContent()) > self::MAX_BODY_BYTES) {
            return response()->json(['message' => __('messages.oauth_webhook.too_large')], 413);
        }

        $verification = $resolved->verification($request);
        if ($verification !== null) {
            return $verification;
        }
        if (! $request->isMethod('POST')) {
            return response()->json(['message' => __('messages.oauth_webhook.not_found')], 404);
        }

        $client = app(OAuthAppCredentials::class)->for($resolved->name());
        $stores = $client === null ? null : $resolved->storesFor($request, $client);
        if ($stores === null) {
            return response()->json(['message' => __('messages.oauth_webhook.invalid_signature')], 401);
        }

        $stores = $stores->filter(fn (TenantVaultStore $store): bool => $store->driver === $resolved->driver()
            && $store->status !== TenantVaultStore::STATUS_REAUTH_REQUIRED)->values();
        foreach ($stores as $store) {
            VaultSyncState::for($store)->forceFill(['pull_pending' => true, 'last_webhook_at' => now()])->save();
        }
        if ($stores->isEmpty()) {
            return $this->accepted(0);
        }

        $ids = $stores->pluck('id')->all();
        $seconds = max(1, (int) config('jotter.oauth_vaults.webhook_pull_seconds', 20));
        $files = max(1, (int) config('jotter.oauth_vaults.webhook_pull_files', 200));
        // After the answer is sent (PHP-FPM: fastcgi_finish_request). Run once in long-lived workers.
        $ran = false;
        app()->terminating(function () use (&$ran, $ids, $seconds, $files, $resolved): void {
            if ($ran) {
                return;
            }
            $ran = true;
            $deadline = microtime(true) + $seconds;
            foreach (TenantVaultStore::query()->whereIn('id', $ids)->orderBy('id')->get() as $store) {
                if (microtime(true) > $deadline) {
                    break;
                }
                try {
                    $resolved->pull($store, $files, $deadline);
                } catch (\Throwable $exception) {
                    report($exception);
                }
            }
        });

        return $this->accepted(count($ids));
    }

    private function accepted(int $stores): JsonResponse
    {
        // 200, not 202: Dropbox counts anything else as a failed delivery.
        return response()->json(['message' => __('messages.oauth_webhook.accepted'), 'stores' => $stores], 200);
    }
}
