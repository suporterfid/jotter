<?php

namespace App\Domain\Vault\Store\OAuth;

use RuntimeException;

/**
 * The connect flow stopped for a reason the admin can act on. $reason is a
 * short code the Storage page shows (`state_invalid`, `denied`,
 * `other_account`, `no_refresh_token`, `store_gone`, `app_not_configured`).
 */
final class OAuthConnectRefused extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly ?int $tenantId = null)
    {
        parent::__construct($reason);
    }
}
