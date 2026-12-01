<?php

use App\Enums\ServerStatus;
use App\Jobs\PrunePmaSsoSessionsJob;
use App\Livewire\Databases\DatabaseManager;
use App\Models\Account;
use App\Models\Database;
use App\Models\Package;
use App\Models\PmaSsoSession;
use App\Models\PmaSsoToken;
use App\Models\Server;
use App\Models\User;
use App\Services\AgentClient;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

beforeEach(function () {
    $this->server = Server::factory()->create([
        'name' => 'Node One',
        'status' => ServerStatus::ACTIVE,
        'hostname' => 'node1.example.com',
        'private_ip' => '10.0.0.10',
        'pma_url' => 'https://pma.nexorafox.in',
    ]);

    $this->package = Package::factory()->create([
        'max_databases' => 5,
        'max_db_users' => 5,
    ]);

    $this->customer1 = User::factory()->customer()->create();
    $this->account1 = Account::factory()->create([
        'user_id' => $this->customer1->id,
        'server_id' => $this->server->id,
        'package_id' => $this->package->id,
        'linux_username' => 'alicecorp',
        'primary_domain' => 'alicecorp.com',
    ]);

    $this->db1 = Database::create([
        'account_id' => $this->account1->id,
        'name' => 'alicecorp_wp',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
    ]);

    $this->customer2 = User::factory()->customer()->create();
    $this->account2 = Account::factory()->create([
        'user_id' => $this->customer2->id,
        'server_id' => $this->server->id,
        'package_id' => $this->package->id,
        'linux_username' => 'bobinc',
        'primary_domain' => 'bobinc.com',
    ]);

    $this->db2 = Database::create([
        'account_id' => $this->account2->id,
        'name' => 'bobinc_shop',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
    ]);

    $this->sharedSecret = 'test-secret-key-12345678901234567890';
    Config::set('hpanel.pma_shared_secret', $this->sharedSecret);
});

function pmaRedeemHeaders(string $token, int|string $nodeId, string $secret, ?int $timestamp = null): array
{
    $ts = (string) ($timestamp ?? time());

    return [
        'X-PMA-Timestamp' => $ts,
        'X-PMA-Signature' => hash_hmac('sha256', "{$ts}.{$token}.{$nodeId}", $secret),
    ];
}

test('customer can launch PMA SSO on configured node and receives node-bound token redirect', function () {
    $node2 = Server::factory()->create([
        'name' => 'Node Two',
        'status' => ServerStatus::ACTIVE,
        'hostname' => 'node2.example.com',
        'private_ip' => '10.0.0.12',
        'pma_url' => 'https://pma2.example.com',
    ]);

    $node2Account = Account::factory()->create([
        'user_id' => $this->customer1->id,
        'server_id' => $node2->id,
        'package_id' => $this->package->id,
        'linux_username' => 'alicenode2',
        'primary_domain' => 'alicenode2.com',
    ]);

    Database::create([
        'account_id' => $node2Account->id,
        'name' => 'alicenode2_db',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
    ]);

    $response = $this->actingAs($this->customer1)
        ->get(route('accounts.databases.pma_sso', [
            'account' => $node2Account,
            'db' => 'alicenode2_db',
        ]));

    $response->assertRedirect();
    $targetUrl = $response->headers->get('Location');
    expect($targetUrl)->toStartWith('https://pma2.example.com/signon.php?token=');

    $parts = parse_url($targetUrl);
    parse_str($parts['query'] ?? '', $query);
    $rawToken = $query['token'] ?? '';

    expect(strlen($rawToken))->toBe(64);

    $tokenRecord = PmaSsoToken::where('account_id', $node2Account->id)->latest()->first();
    expect($tokenRecord)->not->toBeNull()
        ->and($tokenRecord->server_id)->toBe($node2->id)
        ->and($tokenRecord->user_id)->toBe($this->customer1->id)
        ->and($tokenRecord->token_hash)->toBe(hash('sha256', $rawToken))
        ->and($tokenRecord->target_db)->toBe('alicenode2_db')
        ->and($tokenRecord->used_at)->toBeNull()
        ->and($tokenRecord->isValid())->toBeTrue();
});

test('launch without server pma_url shows setup message and never derives URL from hostname', function () {
    $nodeWithoutPma = Server::factory()->create([
        'name' => 'FRA Edge 3',
        'status' => ServerStatus::ACTIVE,
        'hostname' => 'fra3.example.com',
        'private_ip' => '10.0.0.13',
        'pma_url' => null,
    ]);

    $accountNoPma = Account::factory()->create([
        'user_id' => $this->customer1->id,
        'server_id' => $nodeWithoutPma->id,
        'package_id' => $this->package->id,
        'linux_username' => 'franode',
        'primary_domain' => 'franode.com',
    ]);

    $response = $this->actingAs($this->customer1)
        ->get(route('accounts.databases.pma_sso', ['account' => $accountNoPma]));

    $response->assertRedirect(route('accounts.databases', $accountNoPma))
        ->assertSessionHas('error', 'phpMyAdmin is not set up on FRA Edge 3');

    expect($response->headers->get('Location'))->not->toContain('pma.fra3.example.com');
    expect(PmaSsoToken::where('account_id', $accountNoPma->id)->count())->toBe(0);

    Livewire::actingAs($this->customer1)
        ->test(DatabaseManager::class, ['account' => $accountNoPma])
        ->call('openPhpMyAdmin')
        ->assertSee('phpMyAdmin is not set up on FRA Edge 3')
        ->assertNoRedirect();
});

test('cross-tenant access is denied for launching PMA SSO', function () {
    // Customer 1 cannot launch SSO for Customer 2's account
    $this->actingAs($this->customer1)
        ->get(route('accounts.databases.pma_sso', ['account' => $this->account2]))
        ->assertForbidden();

    // Customer 1 cannot request SSO on account 1 with Customer 2's database target
    $this->actingAs($this->customer1)
        ->get(route('accounts.databases.pma_sso', [
            'account' => $this->account1,
            'db' => 'bobinc_shop',
        ]))
        ->assertForbidden();
});

test('redeem endpoint accepts remote node HMAC, binds to token server_id, and enforces single-use', function () {
    $rawToken = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $rawToken);

    $tokenRecord = PmaSsoToken::create([
        'account_id' => $this->account1->id,
        'server_id' => $this->server->id,
        'user_id' => $this->customer1->id,
        'token_hash' => $tokenHash,
        'target_db' => 'alicecorp_wp',
        'ip_address' => '198.51.100.10',
        'expires_at' => now()->addSeconds(60),
    ]);

    $mockClient = Mockery::mock(AgentClient::class);
    $mockClient->shouldReceive('execute')
        ->once()
        ->withArgs(function ($server, $action, $payload) {
            return $server->id === $this->server->id
                && $action === 'db.sso_create'
                && $payload['account_username'] === 'alicecorp'
                && $payload['database'] === 'alicecorp_wp';
        })
        ->andReturn([
            'success' => true,
            'data' => [
                'db_user' => 'pma_testuser01',
                'db_password' => 'TempSecretPass2026!',
                'database' => 'alicecorp_wp',
            ],
            'logs' => ['created temporary MariaDB SSO user'],
        ]);
    $this->app->instance(AgentClient::class, $mockClient);

    // Non-loopback remote node IP is permitted when HMAC signature & node_id are valid
    $headers = pmaRedeemHeaders($rawToken, $this->server->id, $this->sharedSecret);

    $response = $this->withHeaders($headers)
        ->postJson('/internal/pma/redeem', [
            'token' => $rawToken,
            'node_id' => $this->server->id,
        ], ['REMOTE_ADDR' => '203.0.113.50']);

    $response->assertOk()
        ->assertJson([
            'user' => 'pma_testuser01',
            'password' => 'TempSecretPass2026!',
            'database' => 'alicecorp_wp',
        ]);

    $tokenRecord->refresh();
    expect($tokenRecord->used_at)->not->toBeNull()
        ->and($tokenRecord->isValid())->toBeFalse();

    $session = PmaSsoSession::where('account_id', $this->account1->id)->latest()->first();
    expect($session)->not->toBeNull()
        ->and($session->server_id)->toBe($this->server->id);

    // Replay with the exact same token returns generic 403
    $secondResponse = $this->withHeaders($headers)
        ->postJson('/internal/pma/redeem', [
            'token' => $rawToken,
            'node_id' => $this->server->id,
        ], ['REMOTE_ADDR' => '203.0.113.50']);

    $secondResponse->assertForbidden()
        ->assertExactJson(['message' => 'Forbidden']);
});

test('token created for node 1 is rejected when redeemed with node_id 4', function () {
    $node4 = Server::factory()->create([
        'id' => 4,
        'name' => 'Node Four',
        'status' => ServerStatus::ACTIVE,
        'hostname' => 'node4.example.com',
        'private_ip' => '10.0.0.14',
        'pma_url' => 'https://pma4.example.com',
    ]);

    $rawToken = bin2hex(random_bytes(32));
    $tokenRecord = PmaSsoToken::create([
        'account_id' => $this->account1->id,
        'server_id' => $this->server->id,
        'user_id' => $this->customer1->id,
        'token_hash' => hash('sha256', $rawToken),
        'target_db' => 'alicecorp_wp',
        'ip_address' => '198.51.100.10',
        'expires_at' => now()->addSeconds(60),
    ]);

    $mockClient = Mockery::mock(AgentClient::class);
    $mockClient->shouldNotReceive('execute');
    $this->app->instance(AgentClient::class, $mockClient);

    // Valid signature signed by Node 4 presenting Node 1's token -> MUST fail 403 generically
    $headers = pmaRedeemHeaders($rawToken, $node4->id, $this->sharedSecret);

    $response = $this->withHeaders($headers)
        ->postJson('/internal/pma/redeem', [
            'token' => $rawToken,
            'node_id' => $node4->id,
        ], ['REMOTE_ADDR' => '203.0.113.44']);

    $response->assertForbidden()
        ->assertExactJson(['message' => 'Forbidden']);

    $tokenRecord->refresh();
    expect($tokenRecord->used_at)->toBeNull();
});

test('redeem endpoint rejects expired tokens with generic 403', function () {
    $rawToken = bin2hex(random_bytes(32));

    PmaSsoToken::create([
        'account_id' => $this->account1->id,
        'server_id' => $this->server->id,
        'user_id' => $this->customer1->id,
        'token_hash' => hash('sha256', $rawToken),
        'target_db' => 'alicecorp_wp',
        'ip_address' => '127.0.0.1',
        'expires_at' => now()->subSeconds(10),
    ]);

    $headers = pmaRedeemHeaders($rawToken, $this->server->id, $this->sharedSecret);

    $this->withHeaders($headers)
        ->postJson('/internal/pma/redeem', [
            'token' => $rawToken,
            'node_id' => $this->server->id,
        ], ['REMOTE_ADDR' => '203.0.113.50'])
        ->assertForbidden()
        ->assertExactJson(['message' => 'Forbidden']);
});

test('redeem endpoint rejects wrong signature, legacy header mismatch, or >60s skew with generic 403', function () {
    $rawToken = bin2hex(random_bytes(32));

    PmaSsoToken::create([
        'account_id' => $this->account1->id,
        'server_id' => $this->server->id,
        'user_id' => $this->customer1->id,
        'token_hash' => hash('sha256', $rawToken),
        'target_db' => 'alicecorp_wp',
        'ip_address' => '127.0.0.1',
        'expires_at' => now()->addSeconds(60),
    ]);

    // 1. Wrong X-PMA-Signature
    $this->withHeaders([
        'X-PMA-Timestamp' => (string) time(),
        'X-PMA-Signature' => 'invalid-hmac-signature-abcdef',
    ])->postJson('/internal/pma/redeem', [
        'token' => $rawToken,
        'node_id' => $this->server->id,
    ], ['REMOTE_ADDR' => '203.0.113.50'])
        ->assertForbidden()
        ->assertExactJson(['message' => 'Forbidden']);

    // 2. Signature missing node_id in HMAC canonical string
    $ts = (string) time();
    $this->withHeaders([
        'X-PMA-Timestamp' => $ts,
        'X-PMA-Signature' => hash_hmac('sha256', $ts.'.'.$rawToken, $this->sharedSecret),
    ])->postJson('/internal/pma/redeem', [
        'token' => $rawToken,
        'node_id' => $this->server->id,
    ], ['REMOTE_ADDR' => '203.0.113.50'])
        ->assertForbidden()
        ->assertExactJson(['message' => 'Forbidden']);

    // 3. Timestamp skew > 60 seconds
    $oldTs = time() - 75;
    $this->withHeaders(pmaRedeemHeaders($rawToken, $this->server->id, $this->sharedSecret, $oldTs))
        ->postJson('/internal/pma/redeem', [
            'token' => $rawToken,
            'node_id' => $this->server->id,
        ], ['REMOTE_ADDR' => '203.0.113.50'])
        ->assertForbidden()
        ->assertExactJson(['message' => 'Forbidden']);
});

test('redeem endpoint is rate limited to 30 requests per minute per IP', function () {
    $rawToken = bin2hex(random_bytes(32));

    for ($i = 0; $i < 30; $i++) {
        $this->withHeaders([
            'X-PMA-Timestamp' => (string) time(),
            'X-PMA-Signature' => 'wrong-signature',
        ])->postJson('/internal/pma/redeem', [
            'token' => $rawToken,
            'node_id' => $this->server->id,
        ], ['REMOTE_ADDR' => '198.51.100.77'])
            ->assertForbidden();
    }

    $this->withHeaders([
        'X-PMA-Timestamp' => (string) time(),
        'X-PMA-Signature' => 'wrong-signature',
    ])->postJson('/internal/pma/redeem', [
        'token' => $rawToken,
        'node_id' => $this->server->id,
    ], ['REMOTE_ADDR' => '198.51.100.77'])
        ->assertStatus(429);
});

test('no plaintext passwords or credentials are stored in database', function () {
    $tokenColumns = Schema::getColumnListing('pma_sso_tokens');
    expect($tokenColumns)->not->toContain('password')
        ->and($tokenColumns)->not->toContain('db_password')
        ->and($tokenColumns)->toContain('server_id');

    $sessionColumns = Schema::getColumnListing('pma_sso_sessions');
    expect($sessionColumns)->not->toContain('password')
        ->and($sessionColumns)->not->toContain('db_password')
        ->and($sessionColumns)->toContain('server_id');

    $session = PmaSsoSession::create([
        'account_id' => $this->account1->id,
        'server_id' => $this->server->id,
        'user_id' => $this->customer1->id,
        'db_user' => 'pma_testuser01',
        'target_db' => 'alicecorp_wp',
        'expires_at' => now()->addMinutes(30),
    ]);

    $rawRecord = (array) DB::table('pma_sso_sessions')->where('id', $session->id)->first();
    foreach ($rawRecord as $col => $val) {
        expect(strtolower($col))->not->toContain('password');
    }
});

test('PrunePmaSsoSessionsJob drops expired and 30+ minute old sessions across nodes', function () {
    $node2 = Server::factory()->create([
        'name' => 'Node Two',
        'status' => ServerStatus::ACTIVE,
        'hostname' => 'node2.example.com',
        'private_ip' => '10.0.0.22',
        'pma_url' => 'https://pma2.example.com',
    ]);

    $accountNode2 = Account::factory()->create([
        'user_id' => $this->customer1->id,
        'server_id' => $node2->id,
        'package_id' => $this->package->id,
        'linux_username' => 'alicetwo',
        'primary_domain' => 'alicetwo.com',
    ]);

    $expiredSession = PmaSsoSession::create([
        'account_id' => $this->account1->id,
        'server_id' => $this->server->id,
        'user_id' => $this->customer1->id,
        'db_user' => 'pma_expireduser1',
        'target_db' => 'alicecorp_wp',
        'expires_at' => now()->subMinutes(5),
    ]);

    $staleCreatedSession = PmaSsoSession::create([
        'account_id' => $accountNode2->id,
        'server_id' => $node2->id,
        'user_id' => $this->customer1->id,
        'db_user' => 'pma_staleuser9',
        'target_db' => null,
        'expires_at' => now()->addMinutes(10),
    ]);
    DB::table('pma_sso_sessions')
        ->where('id', $staleCreatedSession->id)
        ->update(['created_at' => now()->subMinutes(35)]);

    $activeSession = PmaSsoSession::create([
        'account_id' => $this->account1->id,
        'server_id' => $this->server->id,
        'user_id' => $this->customer1->id,
        'db_user' => 'pma_activeuser2',
        'target_db' => 'alicecorp_wp',
        'expires_at' => now()->addMinutes(25),
    ]);

    $mockClient = Mockery::mock(AgentClient::class);
    $mockClient->shouldReceive('execute')
        ->once()
        ->withArgs(function ($server, $action, $payload) {
            return $server->id === $this->server->id
                && $action === 'db.sso_revoke'
                && $payload['db_user'] === 'pma_expireduser1';
        })
        ->andReturn([
            'success' => true,
            'data' => ['db_user' => 'pma_expireduser1', 'revoked' => true],
            'logs' => ['revoked temporary MariaDB SSO user'],
        ]);

    $mockClient->shouldReceive('execute')
        ->once()
        ->withArgs(function ($server, $action, $payload) use ($node2) {
            return $server->id === $node2->id
                && $action === 'db.sso_revoke'
                && $payload['db_user'] === 'pma_staleuser9';
        })
        ->andReturn([
            'success' => true,
            'data' => ['db_user' => 'pma_staleuser9', 'revoked' => true],
            'logs' => ['revoked temporary MariaDB SSO user'],
        ]);

    $this->app->instance(AgentClient::class, $mockClient);

    dispatch_sync(new PrunePmaSsoSessionsJob);

    expect($expiredSession->fresh()->revoked_at)->not->toBeNull()
        ->and($staleCreatedSession->fresh()->revoked_at)->not->toBeNull()
        ->and($activeSession->fresh()->revoked_at)->toBeNull();
});
