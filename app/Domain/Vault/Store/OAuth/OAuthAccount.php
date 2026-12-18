<?php

namespace App\Domain\Vault\Store\OAuth;

/** Who authorized: the provider's stable account id and a display name. */
final class OAuthAccount
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly ?string $email = null,
    ) {}
}
