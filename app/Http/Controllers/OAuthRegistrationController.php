<?php

namespace App\Http\Controllers;

use App\Domain\OAuth\OAuthError;
use App\Domain\OAuth\OAuthServer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * RFC 7591 dynamic client registration, limited per IP.
 */
final class OAuthRegistrationController extends Controller
{
    public function __construct(private readonly OAuthServer $server) {}

    public function store(Request $request): JsonResponse
    {
        $key = 'oauth:register:'.$request->ip();
        $max = max(1, (int) config('jotter.oauth.registrations_per_hour', 10));
        if (RateLimiter::tooManyAttempts($key, $max)) {
            return response()->json(['error' => 'slow_down', 'error_description' => 'Too many registrations from this address.'], 429, [
                'Retry-After' => (string) RateLimiter::availableIn($key),
            ]);
        }
        RateLimiter::hit($key, 3600);

        try {
            ['client' => $client, 'secret' => $secret] = $this->server->register((array) $request->json()->all(), $request->ip());
        } catch (OAuthError $error) {
            $this->logRefused($error, (array) $request->json()->all());

            return response()->json($error->toArray(), $error->status, ['Cache-Control' => 'no-store']);
        }

        return response()->json(array_filter([
            'client_id' => $client->client_id,
            'client_id_issued_at' => $client->created_at?->getTimestamp(),
            'client_secret' => $secret,
            'client_secret_expires_at' => $secret === null ? null : 0,
            'client_name' => $client->name,
            'redirect_uris' => $client->redirect_uris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => $client->auth_method,
        ], static fn ($value): bool => $value !== null), 201, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_SLASHES);
    }

    /**
     * Platforms answer a refused registration with a generic error, so this
     * log is how an operator learns the exact callback to allow (guide §3.3,
     * #498). Metadata only: no IP, no secrets, every value truncated.
     *
     * @param array<string, mixed> $metadata
     */
    private function logRefused(OAuthError $error, array $metadata): void
    {
        $short = static fn (mixed $value, int $max = 200): string => mb_substr(is_scalar($value) ? (string) $value : (string) json_encode($value, JSON_UNESCAPED_SLASHES), 0, $max);
        $uris = is_array($metadata['redirect_uris'] ?? null) ? array_slice($metadata['redirect_uris'], 0, 10) : [];

        try {
            Log::channel('oauth')->info('oauth.registration_refused', [
                'error' => $error->error,
                'description' => $short($error->description, 300),
                'client_name' => $short($metadata['client_name'] ?? '', 120),
                'redirect_uris' => array_map(static fn (mixed $uri): string => $short($uri), $uris),
                'token_endpoint_auth_method' => $short($metadata['token_endpoint_auth_method'] ?? '', 40),
                'grant_types' => array_map(static fn (mixed $type): string => $short($type, 40), array_slice((array) ($metadata['grant_types'] ?? []), 0, 5)),
            ]);
        } catch (\Throwable) {
            // Logging must never turn a refusal into a 500.
        }
    }
}
