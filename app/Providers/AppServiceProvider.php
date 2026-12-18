<?php

namespace App\Providers;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One S3 client and store view per request: reads are memoized per request (#446).
        $this->app->scoped(\App\Domain\Vault\Store\S3\S3StoreFactory::class);
        $this->app->scoped(\App\Domain\Vault\Store\Dropbox\DropboxStoreFactory::class);
        // The GitHub App registered from the admin panel, read once per request or job.
        $this->app->scoped(\App\Domain\Vault\Store\GitHub\GitHubAppRegistry::class);
        // OAuth cloud-drive providers (#525); each driver registers itself here (Dropbox: #526).
        $this->app->singleton(\App\Domain\Vault\Store\OAuth\OAuthProviders::class, function (): \App\Domain\Vault\Store\OAuth\OAuthProviders {
            $providers = new \App\Domain\Vault\Store\OAuth\OAuthProviders;
            $providers->register(new \App\Domain\Vault\Store\Dropbox\DropboxOAuthProvider);

            return $providers;
        });

        $this->app->singleton(\App\Domain\Auth\Oidc\OidcClientInterface::class, function (): \App\Domain\Auth\Oidc\OidcClientInterface {
            return new \App\Domain\Auth\Oidc\JumbojettOidcClient;
        });

        $this->app->singleton(\App\Domain\Auth\Contracts\IdentityProvider::class, function (): \App\Domain\Auth\Contracts\IdentityProvider {
            $provider = config('jotter.auth_provider', 'local');

            $inner = match ($provider) {
                'grandpasson' => new \App\Domain\Auth\Providers\GrandpaSSOnIdentityProvider,
                'oidc' => new \App\Domain\Auth\Providers\OidcIdentityProvider(
                    app(\App\Domain\Auth\Oidc\OidcAuthenticationService::class),
                ),
                default => new \App\Domain\Auth\Providers\LocalIdentityProvider,
            };

            // Bearer machine/OAuth tokens are resolved and scoped here, for every
            // provider (docs/decisions.md — scoped credentials).
            return new \App\Domain\Auth\CredentialScopedIdentityProvider($inner);
        });

        $this->app->bind(\App\Domain\OAuth\HostResolver::class, \App\Domain\OAuth\DnsHostResolver::class);
        $this->app->bind(\App\Domain\Semantic\Contracts\EmbeddingProvider::class, \App\Domain\Semantic\OpenAiCompatibleEmbeddings::class);

        $this->app->singleton(\App\Domain\Jobs\Contracts\JobDispatcher::class, function (): \App\Domain\Jobs\Contracts\JobDispatcher {
            $dispatcher = config('jotter.job_dispatcher', 'local');

            return match ($dispatcher) {
                'taskconnect' => new \App\Domain\Jobs\TaskConnectJobDispatcher,
                default => new \App\Domain\Jobs\LocalJobDispatcher,
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        \App\Models\Workspace::observe(\App\Observers\WorkspaceObserver::class);

        // Several installations may share one host; stamp every log line with the
        // installation slug so they can be told apart when logs are aggregated.
        $instance = config('jotter.instance_slug');
        if (is_string($instance) && trim($instance) !== '') {
            Log::shareContext(['instance' => trim($instance)]);
        }
    }
}
