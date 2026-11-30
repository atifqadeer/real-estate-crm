<?php
namespace Tests\Feature;

use App\Models\Organization;
use App\Models\PlatformSetting;
use App\Models\SocialAccount;
use App\Models\SocialOauthIdentity;
use App\Models\SocialPlatform;
use App\Models\SocialWebhookSubscription;
use App\Models\User;
use App\Services\Meta\MetaConnectionService;
use App\Services\RoleProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Phase 9 — Lead Setup wizard: status endpoint, verify-token handling and
 * the automatic leadgen subscription when a Page is connected.
 */
class LeadSetupTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;
    private User $admin;
    private User $agencyAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\SocialPlatformSeeder::class);
        $provisioner = app(RoleProvisioner::class);
        $this->org = Organization::factory()->create();
        $provisioner->provisionFor($this->org);
        $this->org->settings()->create([]);

        $member = function (string $email, string $role, bool $agency = false) use ($provisioner) {
            $user = User::create(['name' => $email, 'email' => $email, 'password' => bcrypt('password'), 'is_agency_staff' => $agency]);
            $this->org->users()->attach($user->id, ['status' => 'active', 'joined_at' => now()]);
            $provisioner->assign($this->org, $user, $role);
            return $user;
        };
        $this->admin = $member('admin@test.pk', 'client_admin');
        $this->agencyAdmin = $member('agency@test.pk', 'client_admin', true);
    }

    private function auth(User $user): array
    {
        auth()->forgetGuards();
        return ['Authorization' => 'Bearer ' . $user->createToken('t')->plainTextToken, 'X-Organization-Id' => (string) $this->org->id];
    }

    private function statusUrl(): string
    {
        return "/api/v1/organizations/{$this->org->id}/lead-setup";
    }

    public function test_status_reports_unconfigured_meta_and_no_pages(): void
    {
        $res = $this->getJson($this->statusUrl(), $this->auth($this->admin));
        $res->assertOk()
            ->assertJsonPath('data.meta_configured', false)
            ->assertJsonPath('data.pages', [])
            ->assertJsonPath('data.webhook_verify_token', null)
            ->assertJsonPath('data.webhook_verify_token_set', false)
            ->assertJsonPath('data.can_manage_platform', false);
        // A non-agency user must not cause a token to be created.
        $this->assertDatabaseMissing('platform_settings', ['key' => 'meta_webhook_verify_token']);
    }

    public function test_agency_staff_gets_a_generated_verify_token_once(): void
    {
        $first = $this->getJson($this->statusUrl(), $this->auth($this->agencyAdmin))->assertOk();
        $token = $first->json('data.webhook_verify_token');
        $this->assertNotEmpty($token);
        $first->assertJsonPath('data.webhook_verify_token_set', true)
            ->assertJsonPath('data.can_manage_platform', true);
        $this->assertDatabaseHas('platform_settings', ['key' => 'meta_webhook_verify_token']);

        $second = $this->getJson($this->statusUrl(), $this->auth($this->agencyAdmin))->assertOk();
        $this->assertSame($token, $second->json('data.webhook_verify_token'), 'Token must be stable across views');
    }

    public function test_status_marks_pages_subscribed_or_not(): void
    {
        $fb = SocialPlatform::where('key', 'facebook')->value('id');
        $mk = fn (string $id, string $name) => SocialAccount::create([
            'organization_id' => $this->org->id, 'social_platform_id' => $fb,
            'external_id' => $id, 'display_name' => $name, 'status' => 'connected',
        ]);
        $subscribed = $mk('page-1', 'Subscribed Estates');
        $plain = $mk('page-2', 'Plain Estates');
        SocialWebhookSubscription::create([
            'social_account_id' => $subscribed->id, 'object_type' => 'page',
            'fields' => ['leadgen'], 'status' => 'active',
        ]);

        $res = $this->getJson($this->statusUrl(), $this->auth($this->admin))->assertOk();
        $pages = collect($res->json('data.pages'))->keyBy('display_name');
        $this->assertTrue($pages['Subscribed Estates']['leads_subscribed']);
        $this->assertFalse($pages['Plain Estates']['leads_subscribed']);
    }

    public function test_test_lead_flows_through_ingestion(): void
    {
        $res = $this->postJson($this->statusUrl() . '/test-lead', [], $this->auth($this->admin));
        $res->assertOk()->assertJsonStructure(['data' => ['message', 'lead_id']]);
        $this->assertDatabaseHas('leads', [
            'organization_id' => $this->org->id,
            'full_name' => 'Test Lead (Lead Setup check)',
        ]);
    }

    public function test_connecting_a_page_auto_subscribes_it_to_leadgen(): void
    {
        Http::fake([
            'graph.facebook.com/*/me/accounts*' => Http::response(['data' => [[
                'id' => 'page-9', 'name' => 'Auto Estates', 'access_token' => 'page-token-9',
            ]]]),
            'graph.facebook.com/*/page-9/subscribed_apps' => Http::response(['success' => true]),
            '*' => Http::response([], 404),
        ]);
        $identity = SocialOauthIdentity::create([
            'organization_id' => $this->org->id, 'provider' => 'meta', 'external_user_id' => 'user-1',
            'name' => 'Owner', 'access_token' => 'user-token', 'scopes' => ['pages_show_list', 'leads_retrieval', 'pages_manage_metadata'],
            'connected_by' => $this->admin->id,
        ]);

        $count = app(MetaConnectionService::class)->syncAccounts($this->org, $identity, $this->admin);
        $this->assertSame(1, $count);

        $account = SocialAccount::where('external_id', 'page-9')->firstOrFail();
        $this->assertDatabaseHas('social_webhook_subscriptions', [
            'social_account_id' => $account->id, 'object_type' => 'page', 'status' => 'active',
        ]);
        $this->assertDatabaseHas('social_account_logs', [
            'social_account_id' => $account->id, 'event' => 'leads_subscribed',
        ]);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'page-9/subscribed_apps'));
    }

    public function test_failed_auto_subscribe_never_breaks_the_connection(): void
    {
        Http::fake([
            'graph.facebook.com/*/me/accounts*' => Http::response(['data' => [[
                'id' => 'page-10', 'name' => 'Fragile Estates', 'access_token' => 'page-token-10',
            ]]]),
            'graph.facebook.com/*/page-10/subscribed_apps' => Http::response(['error' => ['message' => 'No permission', 'code' => 200]], 400),
            '*' => Http::response([], 404),
        ]);
        $identity = SocialOauthIdentity::create([
            'organization_id' => $this->org->id, 'provider' => 'meta', 'external_user_id' => 'user-2',
            'name' => 'Owner', 'access_token' => 'user-token', 'scopes' => ['pages_show_list', 'leads_retrieval', 'pages_manage_metadata', 'instagram_basic'],
            'connected_by' => $this->admin->id,
        ]);

        $count = app(MetaConnectionService::class)->syncAccounts($this->org, $identity, $this->admin);
        $this->assertSame(1, $count);
        $account = SocialAccount::where('external_id', 'page-10')->firstOrFail();
        $this->assertSame('connected', $account->status);
        $this->assertDatabaseHas('social_webhook_subscriptions', [
            'social_account_id' => $account->id, 'status' => 'error',
        ]);
        $this->assertDatabaseHas('social_account_logs', [
            'social_account_id' => $account->id, 'event' => 'leads_subscribe_failed',
        ]);
    }
}
