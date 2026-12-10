<?php

use Bcl\Toolkit\Tests\Fixtures\Gated\User;
use Bcl\Toolkit\Tests\TestCase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\ClientRepository;

pest()->extend(TestCase::class)->in('Feature', 'Unit');

/**
 * The real-HTTP MCP fixture: activity log, Passport tables and an
 * ephemeral key pair, the passport api guard, a personal access client,
 * permissive widget gates and one user (returned). Shared by the HTTP
 * suites (McpAdminRouteTest, McpProtocolTest); kept here because
 * --parallel loads only each worker's own test files.
 */
function bootMcpHttpFixture(): User
{
    (require __DIR__.'/../vendor/spatie/laravel-activitylog/database/migrations/create_activity_log_table.php.stub')->up();

    foreach (glob(__DIR__.'/../vendor/laravel/passport/database/migrations/*.php') as $migration) {
        (require $migration)->up();
    }

    Schema::create('users', function ($table) {
        $table->id();
        $table->string('name');
        $table->string('email')->unique();
        $table->string('password');
        $table->timestamps();
    });

    $key = openssl_pkey_new(['private_key_bits' => 2048]);
    openssl_pkey_export($key, $private);

    config([
        'auth.providers.users.model' => User::class,
        'auth.guards.api' => ['driver' => 'passport', 'provider' => 'users'],
        'passport.private_key' => $private,
        'passport.public_key' => openssl_pkey_get_details($key)['key'],
    ]);

    app(ClientRepository::class)->createPersonalAccessGrantClient('pat', 'users');

    Gate::define('widgets.purge', fn (): bool => true);
    Gate::define('widgets.approve', fn (): bool => true);

    return User::create(['name' => 'Jim', 'email' => 'admin@example-org.test', 'password' => 'x']);
}

function mintToken(string ...$scopes): string
{
    return User::first()->createPassportToken('probe', $scopes)->accessToken;
}

function rpc(string $method, array $params = []): array
{
    return ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params];
}

function toolNames($response): array
{
    return collect($response->json('result.tools'))->pluck('name')->all();
}
