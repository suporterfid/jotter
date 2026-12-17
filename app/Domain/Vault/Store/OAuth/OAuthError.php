<?php

namespace App\Domain\Vault\Store\OAuth;

use RuntimeException;

/**
 * A provider refused or failed. The message is the provider's error code or
 * a short description, never a token, code or secret.
 */
final class OAuthError extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status = 0,
        /** The refresh token no longer works: the store needs Reconnect. */
        public readonly bool $grantRevoked = false,
    ) {
        parent::__construct($message);
    }
}
