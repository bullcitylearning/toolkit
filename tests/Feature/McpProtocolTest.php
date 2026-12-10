<?php

use Bcl\Toolkit\Testing\AssertsMcpAuthorization;
use Bcl\Toolkit\Tests\Fixtures\Gated\AdminFixtureServer;
use Bcl\Toolkit\Tests\Fixtures\Gated\AppFixtureServer;
use Bcl\Toolkit\Tests\Fixtures\Gated\ApproveWidgetTool;
use Bcl\Toolkit\Tests\Fixtures\Gated\PurgeEverythingTool;
use Bcl\Toolkit\Tests\Fixtures\VersionedTool;
use Bcl\Toolkit\ToolkitServiceProvider;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use PHPUnit\Framework\AssertionFailedError;
use Spatie\Activitylog\Models\Activity;

/**
 * IT-INFRA-0171: laravel/mcp 1.x serves MCP 2026-07-28 (stateless,
 * server/discover, _meta + mirrored headers) and still answers the legacy
 * initialize handshake. Everything here goes through the real /mcp route,
 * its middleware and the Passport guard, never the in-process harness.
 */
uses(AssertsMcpAuthorization::class);

beforeEach(function () {
    $this->user = bootMcpHttpFixture();

    Mcp::bclWeb(AppFixtureServer::class, admin: AdminFixtureServer::class);
    Route::getRoutes()->refreshNameLookups();
});

function legacyHeaders(string $version): array
{
    return ['MCP-Protocol-Version' => $version];
}

function modernCall(string $name, array $arguments = []): array
{
    return rpc('tools/call', [
        'name' => $name,
        'arguments' => $arguments,
        '_meta' => [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientCapabilities' => (object) [],
        ],
    ]);
}

function modernHeaders(string $method, ?string $name = null): array
{
    return ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => $method, ...$name === null ? [] : ['Mcp-Name' => $name]];
}

describe('both eras (decision 3a, 3b)', function () {
    it('serves a gated tool on /mcp to legacy and modern clients', function () {
        $this->assertMcpServesBothEras('/mcp', ApproveWidgetTool::class, $this->user, ['widget' => 'w1']);
    });

    it('finds the tool on a later tools/list page in both eras (v2.0.1)', function () {
        // laravel/mcp pages tools/list (15 by default). With one tool a page,
        // ApproveWidgetTool is on page 2, so this fails unless the assertion
        // follows nextCursor; v2.0.0 read page 1 only.
        app()->resolving(AppFixtureServer::class, function (AppFixtureServer $server): void {
            $server->defaultPaginationLength = 1;
        });

        $this->assertMcpServesBothEras('/mcp', ApproveWidgetTool::class, $this->user, ['widget' => 'w1']);
    });

    it('serves a gated tool on /mcp/admin to legacy and modern clients', function () {
        $this->assertMcpServesBothEras('/mcp/admin', PurgeEverythingTool::class, $this->user);
    });

    it('answers each legacy initialize with the version asked for, and offers 2025-11-25 to 2024-11-05', function (string $asked, string $answered) {
        $this->withToken(mintToken('mcp:use'))
            ->postJson('/mcp', rpc('initialize', ['protocolVersion' => $asked, 'capabilities' => (object) [], 'clientInfo' => ['name' => 't', 'version' => '1']]))
            ->assertOk()
            ->assertJsonPath('result.protocolVersion', $answered);
    })->with([
        ['2025-03-26', '2025-03-26'],
        ['2025-06-18', '2025-06-18'],
        ['2025-11-25', '2025-11-25'],
        ['2024-11-05', '2025-11-25'],
    ]);

    it('advertises only 2026-07-28 to a modern client', function () {
        $this->withToken(mintToken('mcp:use'))
            ->postJson('/mcp', rpc('server/discover', ['_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                'io.modelcontextprotocol/clientCapabilities' => (object) [],
            ]]), modernHeaders('server/discover'))
            ->assertOk()
            ->assertJsonPath('result.supportedVersions', ['2026-07-28']);
    });

    it('refuses a modern call whose mirrored headers are missing (400, -32020)', function () {
        $this->withToken(mintToken('mcp:use'))
            ->postJson('/mcp', modernCall('approve_widget', ['widget' => 'w1']), ['MCP-Protocol-Version' => '2026-07-28'])
            ->assertStatus(400)
            ->assertJsonPath('error.code', -32020);
    });

    it('fails the both-eras assertion when the tool is not callable', function () {
        Gate::define('widgets.approve', fn (): bool => false);

        expect(fn () => $this->assertMcpServesBothEras('/mcp', ApproveWidgetTool::class, $this->user))
            ->toThrow(AssertionFailedError::class);
    });
});

describe('Origin (decision 3c)', function () {
    it('defaults mcp.allowed_origins to claude.ai only', function () {
        expect(config('mcp.allowed_origins'))->toBe(ToolkitServiceProvider::MCP_ALLOWED_ORIGINS)
            ->and(ToolkitServiceProvider::MCP_ALLOWED_ORIGINS)->toBe(['https://claude.ai']);
    });

    it('accepts claude.ai, no Origin (Claude Code, server-side connectors) and the app itself', function (?string $origin) {
        $this->withToken(mintToken('mcp:use'))
            ->postJson('/mcp', rpc('tools/list'), $origin === null ? [] : ['Origin' => $origin])
            ->assertOk()
            ->assertJsonMissingPath('error');
    })->with([
        'claude.ai' => 'https://claude.ai',
        'no Origin' => null,
        'APP_URL' => fn () => rtrim(config('app.url'), '/'),
    ]);

    it('refuses any other browser origin with a 403, before authentication', function (string $origin) {
        $this->postJson('/mcp', rpc('tools/list'), ['Origin' => $origin])
            ->assertForbidden();
    })->with([
        'https://claude.ai.evil.test',
        'http://claude.ai',
        'https://www.claude.ai',
        'https://evil.test',
        'null',
    ]);

    it('lets an app replace the default list', function () {
        config(['mcp.allowed_origins' => ['https://other.test']]);

        $this->withToken(mintToken('mcp:use'))->postJson('/mcp', rpc('tools/list'), ['Origin' => 'https://claude.ai'])->assertForbidden();
        $this->withToken(mintToken('mcp:use'))->postJson('/mcp', rpc('tools/list'), ['Origin' => 'https://other.test'])->assertOk();
    });

    it('keeps an app-configured list at boot', function () {
        config(['mcp.allowed_origins' => ['https://kept.test']]);

        (new ToolkitServiceProvider(app()))->register();

        expect(config('mcp.allowed_origins'))->toBe(['https://kept.test']);
    });
});

describe('instructions_version in both eras (decision 3d)', function () {
    it('flags a missing or stale instructions_version and stays quiet on the current one', function (?int $sent, bool $flagged, string $era) {
        $arguments = $sent === null ? [] : ['instructions_version' => $sent];

        $response = $era === 'legacy'
            ? $this->withToken(mintToken('mcp:use'))->postJson('/mcp', rpc('tools/call', ['name' => 'versioned_tool', 'arguments' => $arguments]), legacyHeaders('2025-06-18'))
            : $this->withToken(mintToken('mcp:use'))->postJson('/mcp', modernCall('versioned_tool', $arguments), modernHeaders('tools/call', 'versioned_tool'));

        $payload = json_decode($response->assertOk()->json('result.content.0.text'), true);

        expect($payload['ok'])->toBeTrue()
            ->and(array_key_exists('instructions_notice', $payload))->toBe($flagged);
    })->with([
        'missing' => [null, true],
        'stale' => [2, true],
        'current' => [3, false],
    ])->with(['legacy', 'modern']);
});

describe('HTTP gated call (decision 4)', function () {
    it('passes for a capable user on /mcp and /mcp/admin', function () {
        $this->assertGatedToolCallableOverHttp('/mcp', ApproveWidgetTool::class, $this->user, ['widget' => 'w1']);
        $this->assertGatedToolCallableOverHttp('/mcp/admin', 'purge_everything', $this->user);
    });

    it('fails when the capability does not resolve under the api guard', function () {
        Gate::define('widgets.approve', fn (): bool => false);

        expect(fn () => $this->assertGatedToolCallableOverHttp('/mcp', ApproveWidgetTool::class, $this->user, ['widget' => 'w1']))
            ->toThrow(AssertionFailedError::class, 'tool returned isError');
    });

    it('fails when the tool throws', function () {
        expect(fn () => $this->assertGatedToolCallableOverHttp('/mcp', ApproveWidgetTool::class, $this->user, ['fail' => true]))
            ->toThrow(AssertionFailedError::class);
    });

    it('refuses an ungated tool class', function () {
        expect(fn () => $this->assertGatedToolCallableOverHttp('/mcp', VersionedTool::class, $this->user))
            ->toThrow(AssertionFailedError::class, 'is not a GatedTool');
    });
});

describe('protocol audit (decision 7)', function () {
    it('records the legacy header version', function () {
        $this->withToken(mintToken('mcp:use'))
            ->postJson('/mcp', rpc('tools/call', ['name' => 'approve_widget', 'arguments' => ['widget' => 'w1']]), legacyHeaders('2025-06-18'))
            ->assertOk();

        expect(Activity::query()->sole()->properties->only(['protocol_era', 'protocol_version'])->all())
            ->toBe(['protocol_era' => 'legacy', 'protocol_version' => '2025-06-18']);
    });

    it('records null for a legacy client that sends no version header (2025-03-26)', function () {
        $this->withToken(mintToken('mcp:use'))
            ->postJson('/mcp', rpc('tools/call', ['name' => 'approve_widget', 'arguments' => ['widget' => 'w1']]))
            ->assertOk();

        expect(Activity::query()->sole()->properties->only(['protocol_era', 'protocol_version'])->all())
            ->toBe(['protocol_era' => 'legacy', 'protocol_version' => null]);
    });

    it('records the modern _meta version', function () {
        $this->withToken(mintToken('mcp:use'))
            ->postJson('/mcp', modernCall('approve_widget', ['widget' => 'w1']), modernHeaders('tools/call', 'approve_widget'))
            ->assertOk()
            ->assertJsonPath('result.isError', false);

        expect(Activity::query()->sole()->properties->only(['protocol_era', 'protocol_version'])->all())
            ->toBe(['protocol_era' => 'modern', 'protocol_version' => '2026-07-28']);
    });
});
