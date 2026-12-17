<?php

namespace App\Domain\Vault\Store\OAuth;

/** The operator's app at one provider (O1). Never serialized to the API. */
final class OAuthClientCredentials
{
    public const SOURCE_ENV = 'env';

    public const SOURCE_DATABASE = 'database';

    public function __construct(
        public readonly string $clientId,
        public readonly string $clientSecret,
        public readonly ?string $webhookSecret,
        public readonly string $source,
    ) {}
}
