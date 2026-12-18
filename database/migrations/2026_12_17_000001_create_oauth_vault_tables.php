<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Common OAuth base for cloud-drive vault stores (#525, decision "Cloud-drive
 * vault stores over OAuth" O1/O2).
 *
 * - `oauth_app_registrations`: the operator's app per provider; secrets
 *   encrypted with APP_KEY. `.env` takes precedence.
 * - `oauth_connect_states`: single-use connect states (hash only), with the
 *   PKCE verifier encrypted, bound to tenant, admin and (Reconnect) store.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('oauth_app_registrations', function (Blueprint $table): void {
            $table->id();
            $table->string('provider', 32)->unique();
            $table->string('client_id', 255);
            $table->text('client_secret');
            $table->text('webhook_secret')->nullable();
            $table->string('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('oauth_connect_states', function (Blueprint $table): void {
            $table->id();
            $table->char('nonce_hash', 64)->unique();
            $table->string('provider', 32);
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('actor_id')->nullable();
            $table->foreignId('vault_store_id')->nullable()->constrained('vault_stores')->cascadeOnDelete();
            $table->text('code_verifier');
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('oauth_connect_states');
        Schema::dropIfExists('oauth_app_registrations');
    }
};
