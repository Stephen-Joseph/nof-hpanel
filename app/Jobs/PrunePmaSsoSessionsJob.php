<?php

namespace App\Jobs;

use App\Models\PmaSsoSession;
use App\Services\AgentClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class PrunePmaSsoSessionsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public function handle(AgentClient $client): void
    {
        $cutoff = now()->subMinutes(30);

        $expiredSessions = PmaSsoSession::whereNull('revoked_at')
            ->where(function ($query) use ($cutoff): void {
                $query->where('expires_at', '<=', now())
                    ->orWhere('created_at', '<=', $cutoff);
            })
            ->with(['server', 'account.server'])
            ->get();

        foreach ($expiredSessions as $session) {
            $server = $session->server ?? $session->account->server;

            try {
                $result = $client->execute(
                    server: $server,
                    action: 'db.sso_revoke',
                    payload: [
                        'db_user' => $session->db_user,
                    ]
                );

                if ($result['success']) {
                    $session->update(['revoked_at' => now()]);
                }
            } catch (Throwable $e) {
                // Leave revoked_at unset so the next scheduled run retries this node
            }
        }
    }
}
