<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dropbox vault stores (#527, plan §5.3):
 *
 * - `vault_remote_files` also indexes cloud-drive stores. There the path is
 *   store-relative (`<workspace prefix>/<file>`), `rev` is the provider's
 *   revision and `content_hash` Dropbox's block SHA-256; `blob_sha` stays
 *   GitHub's and becomes nullable.
 * - `vault_remote_cursors`: one row per workspace prefix of a store, set when
 *   its index was first loaded from the provider; the change cursor is what
 *   the pull (#528) continues from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vault_remote_files', function (Blueprint $table): void {
            $table->char('blob_sha', 40)->nullable()->change();
            $table->string('rev', 64)->nullable()->after('blob_sha');
            $table->char('content_hash', 64)->nullable()->after('rev');
        });

        Schema::create('vault_remote_cursors', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('vault_store_id')->constrained('vault_stores')->cascadeOnDelete();
            $table->string('prefix', 1024)->collation('utf8mb4_bin');
            $table->text('cursor')->nullable();
            $table->timestamp('seeded_at')->nullable();
            $table->timestamps();
        });
        DB::statement('CREATE INDEX vault_remote_cursors_store_prefix ON vault_remote_cursors (vault_store_id, prefix(191))');
    }

    public function down(): void
    {
        Schema::dropIfExists('vault_remote_cursors');
        Schema::table('vault_remote_files', function (Blueprint $table): void {
            $table->dropColumn(['rev', 'content_hash']);
        });
    }
};
