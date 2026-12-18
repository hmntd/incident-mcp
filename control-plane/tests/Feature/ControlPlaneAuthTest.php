<?php

namespace Tests\Feature;

use App\Services\Auth\ControlPlaneAuthorizer;
use App\Services\Triage\Contracts\TriageRepository;
use Illuminate\Http\Request;
use Laravel\Horizon\Horizon;
use Tests\Support\InMemoryTriageRepository;
use Tests\TestCase;

class ControlPlaneAuthTest extends TestCase
{
    private InMemoryTriageRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repo = new InMemoryTriageRepository;
        $this->app->instance(TriageRepository::class, $this->repo);

        config()->set('triage.auth.api_token', null);
        config()->set('triage.auth.sso_header', null);
        config()->set('triage.auth.sso_allowed_emails', []);
    }

    public function test_open_mode_allows_requests_when_no_auth_configured(): void
    {
        $this->getJson('/api/auth/status')
            ->assertOk()
            ->assertJson([
                'auth_enabled' => false,
                'authenticated' => true,
                'method' => 'open',
                'token_enabled' => false,
                'sso_enabled' => false,
            ]);

        $this->getJson('/api/stats')->assertOk();
        $this->getJson('/api/episodes')->assertOk();
    }

    public function test_bearer_token_and_login_cookie_protect_api_and_horizon(): void
    {
        config()->set('triage.auth.api_token', 'test-control-plane-token');

        $this->getJson('/api/auth/status')
            ->assertOk()
            ->assertJson([
                'auth_enabled' => true,
                'authenticated' => false,
                'method' => 'none',
                'token_enabled' => true,
            ]);

        $this->getJson('/api/episodes')->assertStatus(401);
        $this->getJson('/api/stats')->assertStatus(401);

        // Wrong token rejected
        $this->withHeader('Authorization', 'Bearer wrong-token')
            ->getJson('/api/episodes')
            ->assertStatus(401);

        // Correct bearer token allowed
        $this->withHeader('Authorization', 'Bearer test-control-plane-token')
            ->getJson('/api/episodes')
            ->assertOk();

        // Wrong login token -> 401
        $this->postJson('/api/auth/login', ['token' => 'wrong-token'])
            ->assertStatus(401);

        // Valid login issues HttpOnly cookie usable on subsequent requests
        $login = $this->postJson('/api/auth/login', ['token' => 'test-control-plane-token'])
            ->assertOk()
            ->assertJson([
                'auth_enabled' => true,
                'authenticated' => true,
                'method' => 'cookie',
            ])
            ->assertCookie(ControlPlaneAuthorizer::DEFAULT_COOKIE_NAME);

        $cookieValue = $login->getCookie(ControlPlaneAuthorizer::DEFAULT_COOKIE_NAME, false)?->getValue();
        $this->assertSame('test-control-plane-token', $cookieValue);

        $this->withUnencryptedCookie(ControlPlaneAuthorizer::DEFAULT_COOKIE_NAME, 'test-control-plane-token')
            ->getJson('/api/stats')
            ->assertOk();

        // Logout clears cookie
        $this->postJson('/api/auth/logout')
            ->assertOk()
            ->assertJson([
                'auth_enabled' => true,
                'authenticated' => false,
            ]);

        // Horizon auth closure respects ControlPlaneAuthorizer
        $unauthedReq = Request::create('/horizon', 'GET');
        $this->assertFalse(Horizon::check($unauthedReq));

        $authedReq = Request::create('/horizon', 'GET', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer test-control-plane-token',
        ]);
        $this->assertTrue(Horizon::check($authedReq));
    }

    public function test_sso_proxy_header_and_allowlist_authorization(): void
    {
        config()->set('triage.auth.sso_header', 'X-Forwarded-Email');
        config()->set('triage.auth.sso_allowed_emails', ['oncall@acme.dev']);

        $this->getJson('/api/episodes')->assertStatus(401);

        $this->withHeader('X-Forwarded-Email', 'intruder@example.com')
            ->getJson('/api/episodes')
            ->assertStatus(401);

        $this->withHeader('X-Forwarded-Email', 'oncall@acme.dev')
            ->getJson('/api/auth/status')
            ->assertOk()
            ->assertJson([
                'auth_enabled' => true,
                'authenticated' => true,
                'method' => 'sso',
                'identity' => 'oncall@acme.dev',
                'sso_enabled' => true,
            ]);

        $this->withHeader('X-Forwarded-Email', 'oncall@acme.dev')
            ->getJson('/api/episodes')
            ->assertOk();

        // Git webhooks rely on their own signature/secret rather than UI auth
        $this->postJson('/api/webhooks/git', ['sha' => 'bad'])
            ->assertUnprocessable();
    }
}
