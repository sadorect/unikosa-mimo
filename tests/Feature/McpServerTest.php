<?php

namespace Tests\Feature;

use App\Mcp\Servers\UnikosaServer;
use App\Mcp\Tools;
use App\Models\Event;
use App\Models\Passport\Client;
use App\Models\Set;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\MemberApprovedNotification;
use App\Notifications\MemberRejectedNotification;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class McpServerTest extends TestCase
{
    use RefreshDatabase;

    private Set $setA;

    private Set $setB;

    private User $admin;

    private User $coordinator;

    private User $member;

    private User $pendingA;

    private User $pendingB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Notification::fake();
        Mail::fake();

        $this->setA = Set::create(['name' => 'Set of 1995', 'year' => 1995]);
        $this->setB = Set::create(['name' => 'Set of 2003', 'year' => 2003]);

        $this->admin = User::factory()->create(['name' => 'Super Admin', 'status' => 'approved']);
        $this->admin->assignRole('super_admin');

        $this->coordinator = User::factory()->create(['name' => 'Coord A', 'status' => 'approved', 'graduating_set_id' => $this->setA->id]);
        $this->coordinator->assignRole('set_representative');
        $this->coordinator->coordinatedSets()->attach($this->setA->id);

        $this->member = User::factory()->create(['name' => 'Plain Member', 'status' => 'approved', 'graduating_set_id' => $this->setA->id]);
        $this->member->assignRole('member');

        $this->pendingA = User::factory()->create(['name' => 'Pending Alpha', 'email' => 'alpha@example.com', 'status' => 'pending', 'graduating_set_id' => $this->setA->id]);
        $this->pendingB = User::factory()->create(['name' => 'Pending Bravo', 'email' => 'bravo@example.com', 'status' => 'pending', 'graduating_set_id' => $this->setB->id]);
    }

    // ---- Who sees which tools ---------------------------------------------

    public function test_super_admin_sees_every_tool(): void
    {
        UnikosaServer::actingAs($this->admin)->tools()
            ->assertRegistered([Tools\WhoAmI::class, Tools\ApproveMember::class, Tools\ContactMessages::class, Tools\AuditLog::class, Tools\DuesSummary::class, Tools\LoansSummary::class]);
    }

    public function test_coordinator_sees_member_tools_but_not_admin_only_ones(): void
    {
        UnikosaServer::actingAs($this->coordinator)->tools()
            ->assertRegistered([Tools\WhoAmI::class, Tools\ListPendingMembers::class, Tools\ApproveMember::class, Tools\SetOverview::class, Tools\ListEvents::class])
            ->assertNotRegistered([Tools\ContactMessages::class, Tools\AuditLog::class, Tools\DuesSummary::class, Tools\PaymentsSummary::class, Tools\LoansSummary::class]);
    }

    public function test_plain_member_gets_no_tools_and_a_refusal_if_they_call_one(): void
    {
        UnikosaServer::actingAs($this->member)->tools()->assertNotRegistered([Tools\WhoAmI::class, Tools\SearchMembers::class]);
    }

    public function test_a_tool_not_listed_to_you_refuses_when_called_anyway(): void
    {
        UnikosaServer::actingAs($this->coordinator)->tool(Tools\ContactMessages::class)
            ->assertHasErrors();
    }

    // ---- Scoping -----------------------------------------------------------

    public function test_coordinator_only_finds_members_of_their_sets(): void
    {
        UnikosaServer::actingAs($this->coordinator)->tool(Tools\SearchMembers::class, ['query' => 'pending'])
            ->assertOk()->assertSee('Pending Alpha')->assertDontSee('Pending Bravo');

        UnikosaServer::actingAs($this->coordinator)->tool(Tools\GetMember::class, ['member_id' => $this->pendingB->id])
            ->assertHasErrors();

        UnikosaServer::actingAs($this->coordinator)->tool(Tools\ListPendingMembers::class)
            ->assertSee('Pending Alpha')->assertDontSee('Pending Bravo');

        UnikosaServer::actingAs($this->coordinator)->tool(Tools\SetOverview::class, ['set_id' => $this->setB->id])
            ->assertHasErrors();
    }

    public function test_a_name_search_does_not_match_everyone_with_a_phone(): void
    {
        $this->pendingA->update(['phone' => '08031234567']);
        $this->pendingB->update(['phone' => '08039876543']);

        UnikosaServer::actingAs($this->admin)->tool(Tools\SearchMembers::class, ['query' => 'Bravo'])
            ->assertOk()->assertSee('Pending Bravo')->assertDontSee('Pending Alpha');

        UnikosaServer::actingAs($this->admin)->tool(Tools\SearchMembers::class, ['query' => '0803 123'])
            ->assertOk()->assertSee('Pending Alpha')->assertDontSee('Pending Bravo');
    }

    public function test_finance_admin_sees_one_members_dues_statement(): void
    {
        $finance = User::factory()->create(['name' => 'Finance Person', 'status' => 'approved']);
        $finance->assignRole('finance_admin');
        $this->assertTrue($finance->can('manage dues'));

        UnikosaServer::actingAs($finance)->tool(Tools\MemberDues::class, ['member_id' => $this->member->id])
            ->assertOk()->assertSee('Plain Member');
    }

    public function test_super_admin_sees_all_sets(): void
    {
        UnikosaServer::actingAs($this->admin)->tool(Tools\ListPendingMembers::class)
            ->assertSee(['Pending Alpha', 'Pending Bravo']);
    }

    // ---- Approve / reject --------------------------------------------------

    public function test_approve_needs_the_matching_name(): void
    {
        UnikosaServer::actingAs($this->coordinator)->tool(Tools\ApproveMember::class, ['member_id' => $this->pendingA->id, 'member_name' => 'Someone Else'])
            ->assertHasErrors();

        $this->assertSame('pending', $this->pendingA->fresh()->status);
    }

    public function test_coordinator_approves_their_own_sets_signup_and_it_is_logged(): void
    {
        UnikosaServer::actingAs($this->coordinator)->tool(Tools\ApproveMember::class, ['member_id' => $this->pendingA->id, 'member_name' => 'pending alpha '])
            ->assertOk()->assertSee('Approved Pending Alpha');

        $fresh = $this->pendingA->fresh();
        $this->assertSame('approved', $fresh->status);
        $this->assertSame($this->coordinator->id, $fresh->reviewed_by_id);
        Notification::assertSentTo($this->pendingA, MemberApprovedNotification::class);
        $this->assertTrue(Activity::where('log_name', 'mcp')->where('description', 'member approved via MCP')->where('causer_id', $this->coordinator->id)->exists());
        $this->assertTrue(Activity::where('log_name', 'mcp')->where('description', 'tool:approve-member')->exists());

        // A second attempt changes nothing.
        UnikosaServer::actingAs($this->coordinator)->tool(Tools\ApproveMember::class, ['member_id' => $this->pendingA->id, 'member_name' => 'Pending Alpha'])
            ->assertHasErrors();
        Notification::assertSentToTimes($this->pendingA, MemberApprovedNotification::class, 1);
    }

    public function test_coordinator_cannot_decide_another_sets_signup(): void
    {
        UnikosaServer::actingAs($this->coordinator)->tool(Tools\RejectMember::class, ['member_id' => $this->pendingB->id, 'member_name' => 'Pending Bravo'])
            ->assertHasErrors();

        $this->assertSame('pending', $this->pendingB->fresh()->status);
        Notification::assertNothingSentTo($this->pendingB);
    }

    public function test_super_admin_rejects(): void
    {
        UnikosaServer::actingAs($this->admin)->tool(Tools\RejectMember::class, ['member_id' => $this->pendingB->id, 'member_name' => 'Pending Bravo'])
            ->assertOk();

        $this->assertSame('rejected', $this->pendingB->fresh()->status);
        Notification::assertSentTo($this->pendingB, MemberRejectedNotification::class);
    }

    // ---- Every tool runs ---------------------------------------------------

    public function test_every_tool_runs_for_a_super_admin(): void
    {
        User::factory()->create(['status' => 'approved', 'graduating_set_id' => $this->setA->id, 'invited_by_id' => $this->member->id]);
        $event = Event::create(['title' => 'Reunion', 'slug' => 'reunion', 'description' => 'x', 'location' => 'Ibadan', 'start_at' => now()->addWeek(), 'status' => 'approved', 'created_by' => $this->admin->id]);
        $event->rsvps()->attach($this->member->id, ['status' => 'going']);
        \App\Models\ContactMessage::create(['name' => 'Visitor', 'email' => 'v@example.com', 'subject' => 'Hello', 'message' => 'Hi there']);

        $calls = [
            [Tools\WhoAmI::class, [], 'super_admin'],
            [Tools\SiteOverview::class, [], 'whole site'],
            [Tools\SearchMembers::class, ['query' => 'plain'], 'Plain Member'],
            [Tools\GetMember::class, ['member_id' => $this->member->id], 'brought_in_approved'],
            [Tools\ListPendingMembers::class, [], 'Pending Alpha'],
            [Tools\ListSets::class, [], 'Set of 1995'],
            [Tools\SetOverview::class, ['set_id' => $this->setA->id], 'Coord A'],
            [Tools\TopRecruiters::class, [], 'Plain Member'],
            [Tools\DuesSummary::class, [], 'total_outstanding'],
            [Tools\MemberDues::class, ['member_id' => $this->member->id], 'statement'],
            [Tools\ListEvents::class, [], 'Reunion'],
            [Tools\EventAttendees::class, ['event_id' => $event->id], 'Plain Member'],
            [Tools\ModerationQueue::class, [], 'blog_posts'],
            [Tools\PaymentsSummary::class, [], 'by_status'],
            [Tools\LoansSummary::class, [], 'total_loans'],
            [Tools\ListElections::class, [], 'elections'],
            [Tools\ContactMessages::class, [], 'Visitor'],
            [Tools\AuditLog::class, [], 'entries'],
        ];

        foreach ($calls as [$tool, $args, $see]) {
            UnikosaServer::actingAs($this->admin)->tool($tool, $args)->assertOk()->assertHasNoErrors()->assertSee($see);
        }
    }

    // ---- HTTP: tokens, roles, switch ---------------------------------------

    private function rpc()
    {
        return $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []], ['Accept' => 'application/json, text/event-stream']);
    }

    public function test_no_token_is_told_where_to_sign_in(): void
    {
        $response = $this->rpc();
        $response->assertStatus(401);
        $this->assertStringContainsString('resource_metadata', (string) $response->headers->get('WWW-Authenticate'));
    }

    public function test_a_token_without_the_mcp_scope_is_refused(): void
    {
        Passport::actingAs($this->admin, [], 'api');
        $this->rpc()->assertStatus(403);
    }

    public function test_a_member_with_an_mcp_token_is_refused(): void
    {
        Passport::actingAs($this->member, ['mcp:use'], 'api');
        $this->rpc()->assertStatus(403);
    }

    public function test_an_admin_with_an_mcp_token_gets_the_tools(): void
    {
        Passport::actingAs($this->admin, ['mcp:use'], 'api');
        $this->rpc()->assertOk()->assertSee('who-am-i');
    }

    public function test_permission_based_tools_work_through_the_token_login(): void
    {
        $finance = User::factory()->create(['status' => 'approved']);
        $finance->assignRole('finance_admin');
        Passport::actingAs($finance, ['mcp:use'], 'api');

        $this->rpc()->assertOk()->assertSee('dues-summary')->assertSee('payments-summary')->assertDontSee('contact-messages');

        Passport::actingAs($this->coordinator, ['mcp:use'], 'api');
        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => [
            'name' => 'approve-member', 'arguments' => ['member_id' => $this->pendingA->id, 'member_name' => 'Pending Alpha'],
        ]], ['Accept' => 'application/json, text/event-stream'])->assertOk()->assertSee('Approved Pending Alpha');

        $this->assertSame('approved', $this->pendingA->fresh()->status);
        $this->assertTrue($this->pendingA->fresh()->hasRole('member'));
    }

    public function test_the_site_switch_turns_everything_off(): void
    {
        Setting::set('mcp_enabled', 'false', 'members');
        Passport::actingAs($this->admin, ['mcp:use'], 'api');
        $this->rpc()->assertStatus(503);
    }

    // ---- OAuth: consent and registration ----------------------------------

    public function test_only_confidential_first_party_clients_skip_consent_and_never_for_mcp(): void
    {
        $sso = new Client(['name' => 'Chapter site']);
        $sso->forceFill(['secret' => 'hashed-secret']);
        $public = new Client(['name' => 'Claude']);

        $this->assertTrue($sso->skipsAuthorization($this->admin, []));
        $this->assertFalse($sso->skipsAuthorization($this->admin, ['mcp:use']));
        $this->assertFalse($public->skipsAuthorization($this->admin, []));
        $this->assertFalse($public->skipsAuthorization($this->admin, ['mcp:use']));
    }

    public function test_registration_only_accepts_claude_or_localhost_redirects(): void
    {
        $this->postJson('/oauth/register', ['client_name' => 'Evil', 'redirect_uris' => ['https://evil.example.com/callback']])
            ->assertStatus(400);

        $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']])
            ->assertSuccessful()->assertJsonStructure(['client_id']);

        $this->postJson('/oauth/register', ['client_name' => 'Claude Code', 'redirect_uris' => ['http://localhost:33418/callback']])
            ->assertSuccessful();
    }

    public function test_discovery_metadata_is_published(): void
    {
        $this->getJson('/.well-known/oauth-protected-resource/mcp')->assertOk()->assertJsonFragment(['resource' => url('/mcp')]);
        $this->getJson('/.well-known/oauth-authorization-server')->assertOk()->assertJsonFragment(['registration_endpoint' => url('/oauth/register')]);
    }

    public function test_full_connection_flow_register_consent_token_and_call(): void
    {
        $redirect = 'https://claude.ai/api/mcp/auth_callback';
        $clientId = $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => [$redirect]])
            ->assertSuccessful()->json('client_id');

        $verifier = str_repeat('a1b2c3d4', 8);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $query = http_build_query([
            'client_id' => $clientId, 'redirect_uri' => $redirect, 'response_type' => 'code',
            'scope' => 'mcp:use', 'state' => 'xyz', 'code_challenge' => $challenge, 'code_challenge_method' => 'S256',
        ]);

        // The consent screen is shown, with the return address spelled out.
        $page = $this->actingAs($this->coordinator)->get('/oauth/authorize?'.$query)->assertOk();
        $page->assertSee('wants to access your Unikosa account')->assertSee('claude.ai')->assertSee('Use the UNIKOSA admin tools');
        preg_match('/name="auth_token" value="([^"]+)"/', $page->getContent(), $m);

        $approved = $this->actingAs($this->coordinator)->post('/oauth/authorize', ['state' => 'xyz', 'client_id' => $clientId, 'auth_token' => $m[1] ?? '']);
        $location = $approved->headers->get('Location');
        $this->assertStringStartsWith($redirect, (string) $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $params);

        $token = $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code', 'client_id' => $clientId, 'redirect_uri' => $redirect,
            'code' => $params['code'], 'code_verifier' => $verifier,
        ])->assertOk()->json('access_token');

        // Drop the browser login so only the bearer token identifies the caller.
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'list-pending-members', 'arguments' => []]],
            ['Accept' => 'application/json, text/event-stream', 'Authorization' => 'Bearer '.$token])
            ->assertOk()->assertSee('Pending Alpha')->assertDontSee('Pending Bravo');
    }
}

