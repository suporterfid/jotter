<?php

namespace App\Domain\Vault\Store\OAuth;

final class OAuthTokens
{
    public function __construct(
        public readonly string $accessToken,
        /** Seconds until the access token expires. */
        public readonly int $expiresIn,
        /** Set on the first exchange and whenever the provider rotates it. */
        public readonly ?string $refreshToken = null,
    ) {}
}
