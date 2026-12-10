<?php

namespace Bcl\Toolkit\Testing;

use Bcl\Toolkit\Mcp\GatedTool;
use Bcl\Toolkit\Mcp\OAuthMetadata;
use Bcl\Toolkit\Mcp\ToolAudit;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Collection;
use Illuminate\Testing\TestResponse;
use Laravel\Mcp\Enums\MetaKey;
use Laravel\Mcp\Enums\ProtocolVersion;
use Laravel\Mcp\Enums\RequestHeader;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Registrar;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Transport\FakeTransporter;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Assert;
use ReflectionProperty;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;

/**
 * Proves the MCP authorization standard in an app's own suite:
 *
 *     uses(AssertsMcpAuthorization::class);
 *
 *     $this->assertEveryToolGated(AdminServer::class);
 *     $this->assertToolHiddenFrom(AppServer::class, ApproveSendTool::class, $plainUser);
 *
 * $tool is a tool class or its MCP name. The hidden/visible checks read the
 * tool list the way tools/list does; the refusal check makes a real
 * tools/call through laravel/mcp's test harness. The two HTTP assertions
 * (assertGatedToolCallableOverHttp, assertMcpServesBothEras) go through
 * the app's real route, middleware and Passport guard instead; the
 * using test class must be a Laravel feature test (it calls postJson).
 */
trait AssertsMcpAuthorization
{
    /**
     * @param  class-string<Server>  $server
     */
    public function assertToolHiddenFrom(string $server, string $tool, Authenticatable $user): void
    {
        Assert::assertNotContains(
            $this->mcpToolName($server, $tool),
            $this->mcpToolNamesListedTo($server, $user),
            "Tool [{$tool}] should be hidden from this user on [{$server}].",
        );
    }

    /**
     * @param  class-string<Server>  $server
     */
    public function assertToolVisibleTo(string $server, string $tool, Authenticatable $user): void
    {
        Assert::assertContains(
            $this->mcpToolName($server, $tool),
            $this->mcpToolNamesListedTo($server, $user),
            "Tool [{$tool}] should be listed for this user on [{$server}].",
        );
    }

    /**
     * A direct tools/call is refused with the standard envelope, even
     * though the tool is hidden from the list.
     *
     * @param  class-string<Server>  $server
     * @param  array<string, mixed>  $arguments
     */
    public function assertToolRefusedFor(string $server, string $tool, Authenticatable $user, array $arguments = []): void
    {
        $instance = $this->mcpTool($server, $tool);

        Assert::assertInstanceOf(GatedTool::class, $instance, "Tool [{$tool}] is not a GatedTool.");

        $server::actingAs($user)
            ->tool($instance, $arguments)
            ->assertHasErrors([json_encode(
                ['error' => 'forbidden', 'capability' => $instance->requiredCapability()],
                JSON_UNESCAPED_SLASHES,
            )]);
    }

    /**
     * The latest mcp audit row for this tool matches. $outcome is ok,
     * error or forbidden; $user, when given, must be the causer.
     */
    public function assertToolAudited(string $server, string $tool, ?Authenticatable $user = null, ?string $outcome = null): void
    {
        $name = $this->mcpToolName($server, $tool);

        $activity = Activity::query()
            ->where('log_name', ToolAudit::LOG_NAME)
            ->latest('id')
            ->get()
            ->first(fn (Activity $a): bool => $a->properties->get('tool') === $name);

        Assert::assertNotNull($activity, "No mcp audit row for tool [{$name}].");
        Assert::assertSame($server, $activity->properties->get('server'), 'Audit row names a different server.');

        if ($outcome !== null) {
            Assert::assertSame($outcome, $activity->properties->get('outcome'));
            Assert::assertSame($outcome === 'forbidden' ? 'tool.refused' : 'tool.called', $activity->event);
        }

        if ($user !== null) {
            Assert::assertTrue(
                $activity->causer?->is($user) ?? false,
                'Audit row is not caused by the expected user.',
            );
        }
    }

    /**
     * Every tool registered on the server declares a capability — the
     * guard for an AdminServer.
     *
     * @param  class-string<Server>  $server
     */
    public function assertEveryToolGated(string $server): void
    {
        foreach ($this->mcpRegisteredTools($server) as $tool) {
            Assert::assertInstanceOf(
                GatedTool::class,
                $tool,
                sprintf('Tool [%s] on [%s] is not a GatedTool.', $tool->name(), $server),
            );
        }
    }

    /**
     * A real HTTP tools/call through the app's own route and middleware
     * (ValidateOrigin, ValidateMcpHeaders, auth:api, throttle) with a
     * Passport bearer token for $user, at the current protocol revision.
     * Asserts the call succeeds: HTTP 200, no JSON-RPC error, and a result
     * that is not isError. This is the check that catches what the
     * in-process harness can't, e.g. a GatedTool whose capability can't
     * resolve under the api guard (laravel_base's User::$guard_name,
     * IT-INFRA-0127/0171).
     *
     * $tool is a tool class or its MCP name. A token for /mcp/admin is
     * minted with the mcp:admin scope, any other path with mcp:use.
     *
     * @param  array<string, mixed>  $arguments
     */
    public function assertGatedToolCallableOverHttp(string $path, string $tool, Authenticatable $user, array $arguments = []): void
    {
        if (class_exists($tool)) {
            Assert::assertTrue(is_a($tool, GatedTool::class, true), "Tool [{$tool}] is not a GatedTool.");
        }

        $name = $this->mcpHttpToolName($tool);
        $token = $this->mcpBearerToken($user, $path);

        $this->assertMcpHttpSucceeded(
            $this->mcpHttp($path, 'tools/call', ['name' => $name, 'arguments' => $arguments], $token),
            "tools/call [{$name}] on {$path}",
        );
    }

    /**
     * The app's MCP endpoint serves both protocol eras over real HTTP with
     * a Passport bearer token (IT-INFRA-0171):
     *
     *  - legacy: an initialize handshake at each of MCP_LEGACY_VERSIONS is
     *    answered with that version, then tools/list lists $tool and a
     *    tools/call of it succeeds, the way today's claude.ai and Claude
     *    Code clients talk;
     *  - modern: server/discover advertises the current revision, then
     *    tools/list and tools/call succeed with _meta and the mirrored
     *    MCP headers;
     *  - Origin: a request from https://claude.ai is accepted, one with no
     *    Origin is accepted, and a foreign browser origin is refused.
     *
     * @param  array<string, mixed>  $arguments
     */
    public function assertMcpServesBothEras(string $path, string $tool, Authenticatable $user, array $arguments = []): void
    {
        $name = $this->mcpHttpToolName($tool);
        $token = $this->mcpBearerToken($user, $path);
        $call = ['name' => $name, 'arguments' => $arguments];

        foreach (self::MCP_LEGACY_VERSIONS as $version) {
            $init = $this->mcpHttp($path, 'initialize', [
                'protocolVersion' => $version,
                'capabilities' => (object) [],
                'clientInfo' => ['name' => 'bcl-toolkit-test', 'version' => '1.0.0'],
            ], $token, legacy: $version);

            $this->assertMcpHttpSucceeded($init, "initialize at {$version} on {$path}");
            Assert::assertSame($version, $init->json('result.protocolVersion'), "initialize at {$version} was answered with another version.");

            Assert::assertContains($name, $this->mcpHttpListedTools($path, $token, $version), "Tool [{$name}] is not listed at {$version} on {$path}.");

            $this->assertMcpHttpSucceeded($this->mcpHttp($path, 'tools/call', $call, $token, legacy: $version), "tools/call [{$name}] at {$version} on {$path}");
        }

        $latest = ProtocolVersion::LATEST->value;

        $discover = $this->mcpHttp($path, 'server/discover', [], $token);
        $this->assertMcpHttpSucceeded($discover, "server/discover on {$path}");
        Assert::assertContains($latest, (array) $discover->json('result.supportedVersions'), "server/discover does not advertise {$latest}.");

        Assert::assertContains($name, $this->mcpHttpListedTools($path, $token), "Tool [{$name}] is not listed at {$latest} on {$path}.");

        $this->assertMcpHttpSucceeded($this->mcpHttp($path, 'tools/call', $call, $token), "tools/call [{$name}] at {$latest} on {$path}");

        $this->assertMcpHttpSucceeded(
            $this->mcpHttp($path, 'tools/list', [], $token, headers: ['Origin' => 'https://claude.ai']),
            "tools/list from Origin https://claude.ai on {$path}",
        );

        $this->mcpHttp($path, 'tools/list', [], $token, headers: ['Origin' => 'https://mcp-origin-probe.invalid'])
            ->assertForbidden();
    }

    /**
     * Every tool name tools/list returns, across all its pages: laravel/mcp
     * pages the list (15 a page by default), so a tool past the first page
     * is only found by following nextCursor (v2.0.1).
     *
     * @return list<string>
     */
    protected function mcpHttpListedTools(string $path, string $token, ?string $legacy = null): array
    {
        $names = [];
        $cursor = null;
        $era = $legacy ?? ProtocolVersion::LATEST->value;

        for ($page = 1; $page <= 50; $page++) {
            $list = $this->mcpHttp($path, 'tools/list', $cursor === null ? [] : ['cursor' => $cursor], $token, legacy: $legacy);
            $this->assertMcpHttpSucceeded($list, "tools/list page {$page} at {$era} on {$path}");

            $names = [...$names, ...collect($list->json('result.tools'))->pluck('name')->all()];
            $cursor = $list->json('result.nextCursor');

            if (! is_string($cursor) || $cursor === '') {
                return $names;
            }
        }

        Assert::fail("tools/list on {$path} at {$era} did not end within 50 pages.");
    }

    /**
     * The legacy (initialize-era) revisions every BCL MCP server keeps
     * serving while a client we use still sends them.
     */
    public const MCP_LEGACY_VERSIONS = ['2025-06-18', '2025-11-25'];

    /**
     * POST one JSON-RPC message the way a real client would. Modern by
     * default: _meta carries the protocol version and client capabilities,
     * and the MCP-Protocol-Version, Mcp-Method and Mcp-Name headers mirror
     * the body. With $legacy, an initialize-era message: no _meta, and the
     * MCP-Protocol-Version header after the handshake (as 2025-06-18+
     * clients send it).
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, string>  $headers
     */
    protected function mcpHttp(string $path, string $method, array $params, string $token, ?string $legacy = null, array $headers = []): TestResponse
    {
        if ($legacy === null) {
            $params['_meta'] = [
                MetaKey::PROTOCOL_VERSION->value => ProtocolVersion::LATEST->value,
                MetaKey::CLIENT_CAPABILITIES->value => (object) [],
            ];

            $message = JsonRpcRequest::from(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params]);

            $headers += [RequestHeader::PROTOCOL_VERSION->value => ProtocolVersion::LATEST->value, ...$message->mirroredHeaders()];
        } elseif ($method !== 'initialize') {
            $headers += [RequestHeader::PROTOCOL_VERSION->value => $legacy];
        }

        // Each real request resolves its guard afresh; the test app would
        // otherwise keep the previous request's user and token (and scopes).
        $this->app['auth']->forgetGuards();

        $response = $this->withToken($token)->postJson($path, [
            'jsonrpc' => '2.0',
            'id' => ++self::$mcpHttpId,
            'method' => $method,
            ...$params === [] ? [] : ['params' => $params],
        ], $headers);

        $this->withoutToken();

        return $response;
    }

    private static int $mcpHttpId = 0;

    protected function assertMcpHttpSucceeded(TestResponse $response, string $what): void
    {
        Assert::assertSame(200, $response->status(), "{$what}: HTTP {$response->status()}: ".mb_substr((string) $response->getContent(), 0, 500));
        Assert::assertNull($response->json('error'), "{$what}: JSON-RPC error ".json_encode($response->json('error')));
        Assert::assertNotTrue($response->json('result.isError'), "{$what}: tool returned isError: ".json_encode($response->json('result.content')));
    }

    /**
     * A Passport personal access token for $user, scoped the way
     * bcl:mcp-token scopes it. Creates the personal access client and an
     * ephemeral key pair when the test app has none, so app suites need
     * no Passport setup of their own.
     */
    protected function mcpBearerToken(Authenticatable $user, string $path): string
    {
        if (config('passport.private_key') === null && ! is_file(Passport::keyPath('oauth-private.key'))) {
            $key = openssl_pkey_new(['private_key_bits' => 2048]);
            openssl_pkey_export($key, $private);

            config([
                'passport.private_key' => $private,
                'passport.public_key' => openssl_pkey_get_details($key)['key'],
            ]);
        }

        $provider = method_exists($user, 'getProviderName') ? $user->getProviderName() : (string) config('auth.guards.api.provider', 'users');

        try {
            app(ClientRepository::class)->personalAccessClient($provider);
        } catch (RuntimeException) {
            app(ClientRepository::class)->createPersonalAccessGrantClient('bcl-toolkit-mcp-test', $provider);
        }

        $scopes = [rtrim($path, '/') === '/mcp/admin' ? OAuthMetadata::ADMIN_SCOPE : Registrar::OAUTH_SCOPE];

        return match (true) {
            method_exists($user, 'createPassportToken') => $user->createPassportToken('bcl-toolkit-mcp-test', $scopes)->accessToken,
            method_exists($user, 'createToken') => $user->createToken('bcl-toolkit-mcp-test', $scopes)->accessToken,
            default => Assert::fail('The user model cannot mint a Passport token (use Bcl\Toolkit\Auth\Concerns\HasApiTokens).'),
        };
    }

    protected function mcpHttpToolName(string $tool): string
    {
        return class_exists($tool) ? $this->app->make($tool)->name() : $tool;
    }

    /**
     * @param  class-string<Server>  $server
     * @return list<string>
     */
    protected function mcpToolNamesListedTo(string $server, Authenticatable $user): array
    {
        $this->app['auth']->guard()->setUser($user);

        return $this->mcpServer($server)
            ->createContext()
            ->tools()
            ->map(fn (Tool $tool): string => $tool->name())
            ->values()
            ->all();
    }

    /**
     * @param  class-string<Server>  $server
     * @return Collection<int, Tool>
     */
    protected function mcpRegisteredTools(string $server): Collection
    {
        $tools = (new ReflectionProperty(Server::class, 'tools'))->getValue($this->mcpServer($server));

        return collect($tools)->map(fn (Tool|string $tool): Tool => is_string($tool) ? $this->app->make($tool) : $tool);
    }

    /**
     * @param  class-string<Server>  $server
     */
    protected function mcpTool(string $server, string $tool): Tool
    {
        $found = $this->mcpRegisteredTools($server)
            ->first(fn (Tool $t): bool => $t::class === $tool || $t->name() === $tool);

        Assert::assertNotNull($found, "Tool [{$tool}] is not registered on [{$server}].");

        return $found;
    }

    /**
     * @param  class-string<Server>  $server
     */
    protected function mcpToolName(string $server, string $tool): string
    {
        return $this->mcpTool($server, $tool)->name();
    }

    /**
     * @param  class-string<Server>  $server
     */
    protected function mcpServer(string $server): Server
    {
        return $this->app->make($server, ['transport' => new FakeTransporter]);
    }
}
