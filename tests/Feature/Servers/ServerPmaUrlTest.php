<?php

use App\Livewire\Servers\ServerForm;
use App\Models\Server;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

test('migration adds nullable unique pma_url and backfills node 1 with nexorafox url', function () {
    expect(Schema::hasColumn('servers', 'pma_url'))->toBeTrue();

    // Simulate pre-migration state where node 1 exists before column backfill runs
    $node1 = Server::factory()->create(['pma_url' => null]);
    $node2 = Server::factory()->create(['pma_url' => null]);

    $migration = require database_path('migrations/2026_12_01_000001_add_pma_url_and_token_server_id.php');
    $migration->down();

    expect(Schema::hasColumn('servers', 'pma_url'))->toBeFalse();

    $migration->up();

    expect(Schema::hasColumn('servers', 'pma_url'))->toBeTrue()
        ->and(DB::table('servers')->where('id', $node1->id)->value('pma_url'))->toBe('https://pma.nexorafox.in')
        ->and(DB::table('servers')->where('id', $node2->id)->value('pma_url'))->toBeNull();
});

test('ServerForm validates pma_url as https host-only with no path and enforces uniqueness', function () {
    $admin = User::factory()->admin()->create();
    Server::factory()->create(['pma_url' => 'https://pma1.example.com']);

    $invalidUrls = [
        'http://pma2.example.com',
        'https://pma2.example.com/phpmyadmin',
        'https://pma2.example.com/',
        'https://pma2.example.com:8443',
        'https://pma2.example.com?foo=bar',
        'https://pma1.example.com',
    ];

    foreach ($invalidUrls as $badUrl) {
        Livewire::actingAs($admin)
            ->test(ServerForm::class)
            ->set('name', 'Node Two')
            ->set('hostname', 'node2.example.com')
            ->set('private_ip', '10.0.0.2')
            ->set('public_ip', '203.0.113.2')
            ->set('pma_url', $badUrl)
            ->set('agent_url', 'https://10.0.0.2:8443')
            ->call('save')
            ->assertHasErrors('pma_url');
    }

    Livewire::actingAs($admin)
        ->test(ServerForm::class)
        ->set('name', 'Node Two')
        ->set('hostname', 'node2.example.com')
        ->set('private_ip', '10.0.0.2')
        ->set('public_ip', '203.0.113.2')
        ->set('pma_url', 'HTTPS://PMA2.EXAMPLE.COM')
        ->set('agent_url', 'https://10.0.0.2:8443')
        ->call('save')
        ->assertHasNoErrors();

    $created = Server::where('hostname', 'node2.example.com')->firstOrFail();
    expect($created->pma_url)->toBe('https://pma2.example.com');
});

test('ServerForm Test phpMyAdmin button requests signon.php without token and expects HTTP 403', function () {
    $admin = User::factory()->admin()->create();

    Http::fake([
        'https://pma-ok.example.com/signon.php' => Http::response('Forbidden', 403),
        'https://pma-bad.example.com/signon.php' => Http::response('Login Page', 200),
    ]);

    Livewire::actingAs($admin)
        ->test(ServerForm::class)
        ->set('pma_url', 'https://pma-ok.example.com')
        ->call('testPhpMyAdmin')
        ->assertHasNoErrors()
        ->assertSet('pmaTestOk', true)
        ->assertSee('SSO Endpoint OK (403)');

    Http::assertSent(fn ($request) => $request->url() === 'https://pma-ok.example.com/signon.php'
        && $request->method() === 'GET');

    Livewire::actingAs($admin)
        ->test(ServerForm::class)
        ->set('pma_url', 'https://pma-bad.example.com')
        ->call('testPhpMyAdmin')
        ->assertSet('pmaTestOk', false)
        ->assertSee('Expected HTTP 403');
});

test('deploy controller serves install-pma.sh and pma/signon.php', function () {
    $this->get('/deploy/install-pma.sh')
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    $this->get('/deploy/pma/signon.php')
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff');
});
