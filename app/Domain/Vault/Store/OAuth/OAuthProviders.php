<?php

namespace App\Domain\Vault\Store\OAuth;

/**
 * The OAuth providers this version knows (bound as a singleton). A provider
 * is usable only when the operator also lists its driver in
 * `JOTTER_VAULT_DRIVERS` (D10): otherwise its routes answer 404.
 */
class OAuthProviders
{
    /** @var array<string, OAuthProvider> */
    private array $providers = [];

    public function register(OAuthProvider $provider): void
    {
        $this->providers[$provider->name()] = $provider;
    }

    public function get(string $name): ?OAuthProvider
    {
        return $this->providers[$name] ?? null;
    }

    /** @return array<string, OAuthProvider> */
    public function all(): array
    {
        return $this->providers;
    }

    /** @return list<string> */
    public function drivers(): array
    {
        return array_values(array_unique(array_map(static fn (OAuthProvider $p): string => $p->driver(), $this->providers)));
    }

    public function forDriver(string $driver): ?OAuthProvider
    {
        foreach ($this->providers as $provider) {
            if ($provider->driver() === $driver) {
                return $provider;
            }
        }

        return null;
    }

    public function isOAuthDriver(string $driver): bool
    {
        return $this->forDriver($driver) !== null;
    }

    /** Registered and its driver turned on by the operator. */
    public function enabled(string $name): ?OAuthProvider
    {
        $provider = $this->get($name);
        if ($provider === null) {
            return null;
        }
        $configured = (array) config('jotter.vault_stores.drivers', []);

        return in_array($provider->driver(), $configured, true) ? $provider : null;
    }

    /** @return list<OAuthProvider> */
    public function allEnabled(): array
    {
        return array_values(array_filter(array_map(fn (string $name): ?OAuthProvider => $this->enabled($name), array_keys($this->providers))));
    }
}
