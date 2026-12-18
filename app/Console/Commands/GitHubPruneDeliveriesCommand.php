<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Forget webhook delivery ids older than 24 h and expired install/connect states (#440, #439, #525). */
final class GitHubPruneDeliveriesCommand extends Command
{
    protected $signature = 'github:prune-deliveries';

    protected $description = 'Delete GitHub webhook delivery ids older than 24 hours and expired GitHub install and OAuth connect states.';

    public function handle(): int
    {
        $deliveries = DB::table('github_webhook_deliveries')->where('received_at', '<', now()->subDay())->delete();
        $states = DB::table('github_install_states')->where('expires_at', '<', now()->subDay())->delete();
        // Cloud-drive OAuth connect states (#525) expire the same way.
        $states += DB::table('oauth_connect_states')->where('expires_at', '<', now()->subDay())->delete();
        $this->line("Deleted {$deliveries} delivery id(s) and {$states} install/connect state(s).");

        return self::SUCCESS;
    }
}
