<?php

namespace Tests\Feature;

use App\OAuth\SealedTokens;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OAuthFlowTest extends TestCase
{
    private const REDIRECT = 'https://claude.ai/api/mcp/auth_callback';

    private const VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk0';

    private const PASSWORD = 'correct horse battery staple';

    private const GARMIN_KEY = 'friend-garmin-key';

    private int $garminTokenStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();

        config(['connector.password_hash' => Hash::make(self::PASSWORD), 'garmin.base_url' => 'https://garmin.test']);

        $payload = rtrim(strtr(base64_encode(json_encode(['exp' => time() + 86400])), '+/', '-_'), '=');
        Http::fake(['garmin.test/personalapitoken-service/*' => fn () => $this->garminTokenStatus === 200
            ? Http::response("header.{$payload}.signature")
            : Http::response('', $this->garminTokenStatus)]);
    }

    private function challenge(string $verifier = self::VERIFIER): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    /** @return array<string, string> */
    private function authorizeParams(array $overrides = []): array
    {
        return [
            'client_id' => 'client-1',
            'redirect_uri' => self::REDIRECT,
            'response_type' => 'code',
            'state' => 'state-1',
            'code_challenge' => $this->challenge(),
            'code_challenge_method' => 'S256',
            'resource' => 'https://garmin.test/mcp',
            ...$overrides,
        ];
    }

    private function login(array $overrides = [], string $password = self::PASSWORD, string $garminKey = self::GARMIN_KEY): TestResponse
    {
        return $this->withoutMiddleware(PreventRequestForgery::class)
            ->post('/oauth/authorize', [...$this->authorizeParams($overrides), 'password' => $password, 'garmin_key' => $garminKey]);
    }

    private function code(array $overrides = []): string
    {
        parse_str((string) parse_url($this->login($overrides)->headers->get('Location'), PHP_URL_QUERY), $query);

        return $query['code'];
    }

    private function exchange(string $code, array $overrides = []): TestResponse
    {
        return $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'client_id' => 'client-1',
            'redirect_uri' => self::REDIRECT,
            'code_verifier' => self::VERIFIER,
            ...$overrides,
        ]);
    }

    private function refresh(string $token, array $overrides = []): TestResponse
    {
        return $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $token, 'client_id' => 'client-1', ...$overrides]);
    }

    public function test_metadata_points_at_this_server(): void
    {
        $this->get('/.well-known/oauth-protected-resource/mcp')
            ->assertOk()
            ->assertJson(['resource' => 'https://garmin.test/mcp', 'authorization_servers' => ['https://garmin.test']]);

        $this->get('/.well-known/oauth-protected-resource')->assertJsonPath('resource', 'https://garmin.test/mcp');

        $this->get('/.well-known/oauth-authorization-server')
            ->assertOk()
            ->assertJson([
                'issuer' => 'https://garmin.test',
                'authorization_endpoint' => 'https://garmin.test/oauth/authorize',
                'token_endpoint' => 'https://garmin.test/oauth/token',
                'registration_endpoint' => 'https://garmin.test/oauth/register',
                'code_challenge_methods_supported' => ['S256'],
                'token_endpoint_auth_methods_supported' => ['none'],
                'scopes_supported' => ['mcp:use', 'offline_access'],
                'authorization_response_iss_parameter_supported' => true,
            ]);
    }

    public function test_registration_accepts_claude_and_rejects_others(): void
    {
        $this->postJson('/oauth/register', ['redirect_uris' => [self::REDIRECT, 'http://localhost:3118/callback']])
            ->assertCreated()
            ->assertJsonStructure(['client_id'])
            ->assertJsonPath('token_endpoint_auth_method', 'none');

        $this->postJson('/oauth/register', ['redirect_uris' => [self::REDIRECT, 'https://evil.example/callback']])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_redirect_uri');

        $this->postJson('/oauth/register', [])->assertStatus(400);
    }

    #[DataProvider('redirects')]
    public function test_redirect_allowlist(string $uri, bool $allowed): void
    {
        $response = $this->get('/oauth/authorize?'.http_build_query($this->authorizeParams(['redirect_uri' => $uri])));

        $response->assertStatus($allowed ? 200 : 400);
    }

    public static function redirects(): array
    {
        return [
            'claude' => [self::REDIRECT, true],
            'localhost, any port' => ['http://localhost:3118/callback', true],
            'loopback ip, any port' => ['http://127.0.0.1:50211/callback', true],
            'loopback without port' => ['http://localhost/callback', true],
            'other host' => ['https://evil.example/api/mcp/auth_callback', false],
            'similar host' => ['https://claude.ai.evil.example/api/mcp/auth_callback', false],
            'loopback lookalike' => ['http://localhost.evil.example/callback', false],
            'userinfo trick' => ['http://localhost@evil.example/callback', false],
            'userinfo on loopback' => ['http://evil@localhost/callback', false],
            'other path' => ['http://localhost:3118/other', false],
            'https loopback' => ['https://localhost/callback', false],
            'loopback with query' => ['http://localhost/callback?x=1', false],
            'claude with extra path' => [self::REDIRECT.'/x', false],
            'chatgpt' => ['https://chatgpt.com/connector_platform_oauth_redirect', true],
            'vscode web' => ['https://vscode.dev/redirect', true],
            'meta muse' => ['https://agent.meta.ai/api/hatch/oauth/callback', true],
            'meta muse lookalike' => ['https://agent.meta.ai.evil.example/api/hatch/oauth/callback', false],
            'gemini cli loopback' => ['http://localhost:7777/oauth/callback', true],
            'loopback root' => ['http://127.0.0.1:33418/', true],
            'loopback without path' => ['http://127.0.0.1:33418', true],
            'chatgpt per-connector' => ['https://chatgpt.com/connector/oauth/AbC123_xY-9', true],
            'chatgpt per-connector, extra path' => ['https://chatgpt.com/connector/oauth/abc/x', false],
            'chatgpt per-connector, query' => ['https://chatgpt.com/connector/oauth/abc?x=1', false],
            'chatgpt per-connector lookalike' => ['https://chatgpt.com.evil.example/connector/oauth/abc', false],
            'chatgpt per-connector, no id' => ['https://chatgpt.com/connector/oauth/', false],
            'chatgpt lookalike' => ['https://chatgpt.com.evil.example/connector_platform_oauth_redirect', false],
            'unlisted custom scheme' => ['cursor://anysphere.cursor-retrieval/oauth/user-garmin/callback', false],
        ];
    }

    public function test_extra_redirect_uris_from_config_are_allowed(): void
    {
        $cursor = 'cursor://anysphere.cursor-retrieval/oauth/user-garmin/callback';
        config(['connector.redirect_uris' => [...config('connector.redirect_uris'), $cursor]]);

        $this->get('/oauth/authorize?'.http_build_query($this->authorizeParams(['redirect_uri' => $cursor])))
            ->assertOk();
    }

    public function test_login_page_is_protected_and_shows_the_redirect_host(): void
    {
        $this->get('/oauth/authorize?'.http_build_query($this->authorizeParams()))
            ->assertOk()
            ->assertSee('claude.ai')
            ->assertSee('name="_token"', false)
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'no-referrer');
    }

    public function test_login_requires_a_csrf_token(): void
    {
        // Laravel skips this check in the testing environment.
        $this->app['env'] = 'local';

        $this->post('/oauth/authorize', [...$this->authorizeParams(), 'password' => self::PASSWORD])
            ->assertStatus(419);
    }

    public function test_requests_without_s256_pkce_go_back_with_an_error(): void
    {
        foreach ([['code_challenge_method' => 'plain'], ['code_challenge' => ''], ['code_challenge' => 'short']] as $bad) {
            $location = $this->get('/oauth/authorize?'.http_build_query($this->authorizeParams($bad)))
                ->assertRedirect()
                ->headers->get('Location');

            $this->assertStringStartsWith(self::REDIRECT.'?error=invalid_request', $location);
            $this->assertStringContainsString('state=state-1', $location);
            $this->assertStringContainsString('iss='.rawurlencode('https://garmin.test'), $location);
        }
    }

    public function test_a_wrong_resource_is_rejected(): void
    {
        $location = $this->get('/oauth/authorize?'.http_build_query($this->authorizeParams(['resource' => 'https://other.example/mcp'])))
            ->headers->get('Location');

        $this->assertStringContainsString('error=invalid_target', $location);
    }

    public function test_a_wrong_password_shows_an_error_and_issues_no_code(): void
    {
        $this->login(password: 'wrong')->assertStatus(422)->assertSee('Wrong password');
    }

    public function test_login_requires_a_garmin_key(): void
    {
        $this->login(garminKey: '  ')->assertStatus(422)->assertSee('Enter your Garmin Personal API key');

        Http::assertNothingSent();
    }

    public function test_a_garmin_key_that_garmin_rejects_issues_no_code(): void
    {
        $this->garminTokenStatus = 401;

        $this->login(garminKey: 'expired-key')->assertStatus(422)->assertSee('Create a new key');

        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'ApiKey expired-key'));
    }

    public function test_the_garmin_key_is_not_checked_before_the_password(): void
    {
        $this->login(password: 'wrong')->assertStatus(422);

        Http::assertNothingSent();
    }

    public function test_tokens_carry_the_garmin_key_through_refresh(): void
    {
        $sealed = app(SealedTokens::class);
        $tokens = $this->exchange($this->code())->json();

        $this->assertSame(self::GARMIN_KEY, $sealed->open($tokens['access_token'], SealedTokens::ACCESS)['garmin_key']);

        $refreshed = $this->refresh($tokens['refresh_token'])->json();

        $this->assertSame(self::GARMIN_KEY, $sealed->open($refreshed['access_token'], SealedTokens::ACCESS)['garmin_key']);
        $this->assertSame(self::GARMIN_KEY, $sealed->open($refreshed['refresh_token'], SealedTokens::REFRESH)['garmin_key']);
    }

    public function test_login_fails_when_no_password_is_configured(): void
    {
        config(['connector.password_hash' => '']);

        $this->login(password: '')->assertStatus(422);
    }

    public function test_login_attempts_are_throttled(): void
    {
        foreach (range(1, 5) as $ignored) {
            $this->login(password: 'wrong')->assertStatus(422);
        }

        $this->login()->assertStatus(429);
    }

    public function test_full_flow_issues_tokens(): void
    {
        $location = $this->login()->assertRedirect()->headers->get('Location');

        $this->assertStringStartsWith(self::REDIRECT.'?code=', $location);
        $this->assertStringContainsString('state=state-1', $location);
        $this->assertStringContainsString('iss=https%3A%2F%2Fgarmin.test', $location);

        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $this->exchange($query['code'])
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonStructure(['access_token', 'refresh_token', 'expires_in', 'scope'])
            ->assertJsonPath('token_type', 'Bearer');
    }

    public function test_the_token_endpoint_accepts_a_loopback_flow(): void
    {
        $uri = 'http://127.0.0.1:50211/callback';

        $this->exchange($this->code(['redirect_uri' => $uri]), ['redirect_uri' => $uri])->assertOk();
    }

    public function test_a_wrong_verifier_is_rejected_and_does_not_burn_the_code(): void
    {
        $code = $this->code();

        $this->exchange($code, ['code_verifier' => str_repeat('a', 43)])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->exchange($code, ['code_verifier' => ''])->assertStatus(400);
        $this->exchange($code)->assertOk();
    }

    public function test_a_code_only_works_once(): void
    {
        $code = $this->code();

        $this->exchange($code)->assertOk();
        $this->exchange($code)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_an_expired_code_is_rejected(): void
    {
        $code = $this->code();

        $this->travel(61)->seconds();

        $this->exchange($code)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_a_code_is_bound_to_its_client_and_redirect(): void
    {
        $code = $this->code();

        $this->exchange($code, ['client_id' => 'other'])->assertStatus(400);
        $this->exchange($code, ['redirect_uri' => 'http://localhost/callback'])->assertStatus(400);
        $this->exchange($code, ['resource' => 'https://other.example/mcp'])->assertStatus(400);
    }

    public function test_refresh_rotates_and_a_used_refresh_token_is_rejected(): void
    {
        $first = $this->exchange($this->code())->json('refresh_token');

        $second = $this->refresh($first)->assertOk()->json('refresh_token');

        $this->assertNotSame($first, $second);
        $this->refresh($first)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->refresh($second)->assertOk();
    }

    public function test_an_expired_refresh_token_is_rejected(): void
    {
        $token = $this->exchange($this->code())->json('refresh_token');

        $this->travel(91)->days();

        $this->refresh($token)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_a_refresh_token_is_bound_to_its_client(): void
    {
        $token = $this->exchange($this->code())->json('refresh_token');

        $this->refresh($token, ['client_id' => 'other'])->assertStatus(400);
    }

    public function test_token_types_cannot_be_swapped(): void
    {
        $tokens = $this->exchange($this->code())->json();

        $this->refresh($tokens['access_token'])->assertStatus(400);
        $this->exchange($tokens['refresh_token'])->assertStatus(400);
        $this->assertNull(app(SealedTokens::class)->open($tokens['refresh_token'], SealedTokens::ACCESS));
    }

    public function test_a_tampered_or_garbage_token_is_rejected(): void
    {
        $tokens = app(SealedTokens::class);
        $sealed = $tokens->seal(SealedTokens::ACCESS, [], 60);

        $this->assertNotNull($tokens->open($sealed, SealedTokens::ACCESS));
        $this->assertNull($tokens->open(substr($sealed, 0, -4).'AAAA', SealedTokens::ACCESS));
        $this->assertNull($tokens->open('garbage', SealedTokens::ACCESS));
        $this->assertNull($tokens->open(null, SealedTokens::ACCESS));
    }

    public function test_an_unknown_grant_is_rejected(): void
    {
        $this->post('/oauth/token', ['grant_type' => 'client_credentials'])
            ->assertStatus(400)
            ->assertJsonPath('error', 'unsupported_grant_type');
    }
}
