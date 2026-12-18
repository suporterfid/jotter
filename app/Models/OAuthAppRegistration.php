<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The operator's OAuth app at one provider (O1), saved from Administration →
 * Storage. One row per provider; the secrets are encrypted with APP_KEY and
 * never leave the server. `.env` takes precedence.
 */
class OAuthAppRegistration extends Model
{
    protected $table = 'oauth_app_registrations';

    protected $guarded = [];

    protected $hidden = ['client_secret', 'webhook_secret'];

    protected function casts(): array
    {
        return [
            'client_secret' => 'encrypted',
            'webhook_secret' => 'encrypted',
        ];
    }
}
