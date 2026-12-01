<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('servers', 'pma_url')) {
            Schema::table('servers', function (Blueprint $table) {
                $table->string('pma_url', 255)->nullable()->unique()->after('edge_dns_ok');
            });

            $defaultPmaUrl = 'https://pma.nexorafox.in';
            $nodeOne = DB::table('servers')->where('id', 1)->first()
                ?? DB::table('servers')->orderBy('id')->first();

            if (
                $nodeOne !== null
                && empty($nodeOne->pma_url)
                && ! DB::table('servers')->where('pma_url', $defaultPmaUrl)->exists()
            ) {
                DB::table('servers')
                    ->where('id', $nodeOne->id)
                    ->update(['pma_url' => $defaultPmaUrl]);
            }
        }

        if (! Schema::hasColumn('pma_sso_tokens', 'server_id')) {
            Schema::table('pma_sso_tokens', function (Blueprint $table) {
                $table->foreignId('server_id')
                    ->nullable()
                    ->after('account_id')
                    ->constrained('servers')
                    ->cascadeOnDelete();
                $table->index(['server_id', 'expires_at']);
            });

            $accountServerMap = DB::table('accounts')->pluck('server_id', 'id');
            DB::table('pma_sso_tokens')
                ->whereNull('server_id')
                ->orderBy('id')
                ->chunkById(100, function ($tokens) use ($accountServerMap): void {
                    foreach ($tokens as $token) {
                        $serverId = $accountServerMap[$token->account_id] ?? null;
                        if ($serverId !== null) {
                            DB::table('pma_sso_tokens')
                                ->where('id', $token->id)
                                ->update(['server_id' => $serverId]);
                        }
                    }
                });
        }

        if (! Schema::hasColumn('pma_sso_sessions', 'server_id')) {
            Schema::table('pma_sso_sessions', function (Blueprint $table) {
                $table->foreignId('server_id')
                    ->nullable()
                    ->after('account_id')
                    ->constrained('servers')
                    ->cascadeOnDelete();
                $table->index(['server_id', 'revoked_at']);
            });

            $accountServerMap = DB::table('accounts')->pluck('server_id', 'id');
            DB::table('pma_sso_sessions')
                ->whereNull('server_id')
                ->orderBy('id')
                ->chunkById(100, function ($sessions) use ($accountServerMap): void {
                    foreach ($sessions as $session) {
                        $serverId = $accountServerMap[$session->account_id] ?? null;
                        if ($serverId !== null) {
                            DB::table('pma_sso_sessions')
                                ->where('id', $session->id)
                                ->update(['server_id' => $serverId]);
                        }
                    }
                });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('pma_sso_sessions', 'server_id')) {
            Schema::table('pma_sso_sessions', function (Blueprint $table) {
                $table->dropForeign(['server_id']);
                $table->dropIndex(['server_id', 'revoked_at']);
                $table->dropColumn('server_id');
            });
        }

        if (Schema::hasColumn('pma_sso_tokens', 'server_id')) {
            Schema::table('pma_sso_tokens', function (Blueprint $table) {
                $table->dropForeign(['server_id']);
                $table->dropIndex(['server_id', 'expires_at']);
                $table->dropColumn('server_id');
            });
        }

        if (Schema::hasColumn('servers', 'pma_url')) {
            Schema::table('servers', function (Blueprint $table) {
                $table->dropUnique(['pma_url']);
                $table->dropColumn('pma_url');
            });
        }
    }
};
