<?php

namespace App\Console\Commands;

use App\Console\Concerns\WritesRawLines;
use App\Domain\Audit\AuditEvent;
use App\Domain\Audit\AuditRecorder;
use App\Domain\OAuth\OAuthServer;
use App\Domain\OAuth\RedirectUriPolicy;
use App\Models\OAuthClient;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Operator-created public OAuth clients for MCP platforms that do not use
 * dynamic registration, such as Gemini Enterprise (guide §5.3, #499). The
 * client has no secret (PKCE S256 only), keeps exactly the redirect URIs given
 * here, and is never removed by `oauth:prune`.
 */
final class OAuthClientCommand extends Command
{
    use WritesRawLines;

    protected $signature = 'oauth:client
                            {name? : Name shown on the consent screen, e.g. "Gemini Enterprise"}
                            {redirect_uri?* : Exact redirect URI(s), e.g. https://vertexaisearch.cloud.google.com/oauth-redirect}
                            {--list : List operator-created clients}
                            {--delete= : Delete the operator-created client with this client_id and revoke its grants}
                            {--json : Emit JSON}';

    protected $description = 'Create, list or delete a public OAuth client for MCP platforms without dynamic registration (Gemini Enterprise).';

    public function handle(OAuthServer $server, RedirectUriPolicy $redirects, AuditRecorder $audit): int
    {
        if ($this->option('list')) {
            return $this->list();
        }
        if ($this->option('delete') !== null) {
            return $this->delete($server, (string) $this->option('delete'));
        }

        $name = trim((string) $this->argument('name'));
        $uris = array_values(array_unique(array_map('trim', (array) $this->argument('redirect_uri'))));
        if ($name === '' || $uris === []) {
            $this->error('Give a name and at least one redirect URI: php artisan oauth:client "Gemini Enterprise" https://vertexaisearch.cloud.google.com/oauth-redirect');

            return self::FAILURE;
        }
        if (count($uris) > 10) {
            $this->error('At most 10 redirect URIs.');

            return self::FAILURE;
        }
        foreach ($uris as $uri) {
            if (! $redirects->isWellFormed($uri)) {
                $this->error("Redirect URI refused: {$uri}. Use https (http only on localhost), with no fragment or user info.");

                return self::FAILURE;
            }
        }

        $client = OAuthClient::create([
            'client_id' => OAuthServer::CLIENT_PREFIX.Str::random(32),
            'kind' => OAuthClient::KIND_MANUAL,
            'name' => mb_substr($name, 0, 120),
            'redirect_uris' => $uris,
            'auth_method' => 'none',
            'secret_hash' => null,
            'registered_ip' => null,
        ]);
        $audit->record(event: AuditEvent::OAUTH_CLIENT_REGISTERED, metadata: [
            'client_id' => $client->client_id, 'name' => $client->name, 'redirect_uris' => $client->redirect_uris, 'origin' => 'manual',
        ]);

        $issuer = OAuthServer::issuer();
        $form = [
            'client_id' => $client->client_id,
            'mcp_server_url' => OAuthServer::resource(),
            'authorization_url' => $issuer.'/oauth/authorize',
            'token_url' => $issuer.'/oauth/token',
            'client_secret' => '',
            'scopes' => 'mcp:read offline_access',
            'pkce' => 'on (S256)',
            'http_basic_authentication' => 'on or off (both work; the password stays empty)',
        ];

        if ($this->option('json')) {
            $this->rawLine((string) json_encode($form + ['name' => $client->name, 'redirect_uris' => $uris], JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->info("Client created: {$client->name}");
        $this->table(['Field', 'Value'], array_map(
            static fn (string $key, string $value): array => [$key, $value === '' ? '(leave empty)' : $value],
            array_keys($form),
            array_values($form),
        ));
        $this->line('Add mcp:write to the scopes only if this platform should be able to write; the person still chooses on the consent screen.');

        return self::SUCCESS;
    }

    private function list(): int
    {
        $clients = OAuthClient::query()->where('kind', OAuthClient::KIND_MANUAL)->orderBy('id')->get();
        $rows = $clients->map(static fn (OAuthClient $client): array => [
            'client_id' => $client->client_id,
            'name' => $client->name,
            'redirect_uris' => implode(' ', (array) $client->redirect_uris),
            'last_used_at' => $client->last_used_at?->toIso8601String() ?? '',
        ])->all();

        if ($this->option('json')) {
            $this->rawLine((string) json_encode($rows, JSON_UNESCAPED_SLASHES));
        } elseif ($rows === []) {
            $this->info('No operator-created OAuth clients.');
        } else {
            $this->table(['client_id', 'name', 'redirect_uris', 'last_used_at'], $rows);
        }

        return self::SUCCESS;
    }

    private function delete(OAuthServer $server, string $clientId): int
    {
        $client = OAuthClient::query()->where('client_id', $clientId)->where('kind', OAuthClient::KIND_MANUAL)->first();
        if ($client === null) {
            $this->error("No operator-created client with client_id {$clientId}.");

            return self::FAILURE;
        }

        foreach ($client->grants()->whereNull('revoked_at')->get() as $grant) {
            $server->revokeGrant($grant, 'client_deleted');
        }
        $client->grants()->delete();
        $client->delete();
        $this->info("Deleted {$clientId} and revoked its connections.");

        return self::SUCCESS;
    }
}
