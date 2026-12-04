<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\OAuthUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Tests\TestCase;

/** Claude as a connector: OAuth discovery, client registration (Claude only) and access for administrators. */
class McpOAuthTest extends TestCase
{
    use RefreshDatabase;

    private function listTools(): TestResponse
    {
        return $this->withHeaders(['Accept' => 'application/json, text/event-stream'])
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
    }

    public function test_discovery_points_claude_to_the_authorization_server(): void
    {
        $this->listTools()->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", resource_metadata="'.url('/.well-known/oauth-protected-resource/mcp').'"');

        $this->getJson('/.well-known/oauth-protected-resource/mcp')->assertOk()
            ->assertJsonPath('resource', url('/mcp'))
            ->assertJsonPath('authorization_servers.0', url('/'));

        $this->getJson('/.well-known/oauth-authorization-server')->assertOk()
            ->assertJsonPath('authorization_endpoint', url('/oauth/authorize'))
            ->assertJsonPath('token_endpoint', url('/oauth/token'))
            ->assertJsonPath('registration_endpoint', url('/oauth/register'))
            ->assertJsonPath('code_challenge_methods_supported', ['S256']);
    }

    public function test_only_claude_can_register_as_a_client(): void
    {
        $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']])
            ->assertSuccessful()
            ->assertJsonStructure(['client_id']);

        $this->postJson('/oauth/register', ['client_name' => 'Iemand', 'redirect_uris' => ['https://evil.example/callback']])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_redirect_uri');
    }

    public function test_an_active_admin_via_oauth_may_use_the_tools_others_not(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $staff = User::factory()->create(['role' => UserRole::Staff]);

        Passport::actingAs(OAuthUser::find($admin->id), ['mcp:use'], 'api');
        $this->listTools()->assertOk()->assertSee('search-products');

        Passport::actingAs(OAuthUser::find($staff->id), ['mcp:use'], 'api');
        $this->listTools()->assertForbidden();

        $admin->update(['is_active' => false]);
        Passport::actingAs(OAuthUser::find($admin->id), ['mcp:use'], 'api');
        $this->listTools()->assertForbidden();
    }

    public function test_the_consent_screen_after_signing_in(): void
    {
        $clientId = $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']])->json('client_id');
        $query = http_build_query([
            'client_id' => $clientId, 'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback', 'response_type' => 'code',
            'scope' => 'mcp:use', 'state' => 'abc', 'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', str_repeat('v', 64), true)), '+/', '-_'), '='), 'code_challenge_method' => 'S256',
        ]);

        $this->get('/oauth/authorize?'.$query)->assertRedirect(route('login'));   // first sign in to the backoffice

        $this->withoutVite();   // the page uses resources/css/app.css, built in the Docker image
        $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
        $this->get('/oauth/authorize?'.$query)->assertOk()->assertSee('Claude');
    }
}
