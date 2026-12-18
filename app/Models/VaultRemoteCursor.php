<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Where a workspace prefix of a cloud-drive store stands with the provider's change feed (#527/#528). */
class VaultRemoteCursor extends Model
{
    protected $table = 'vault_remote_cursors';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['seeded_at' => 'datetime'];
    }
}
