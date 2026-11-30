<?php
namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use App\Services\RoleProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Delete option for added clients: DELETE /organizations/{id}.
 * Agency staff holding organizations.delete in their agency workspace can
 * delete client workspaces (even though inside the client workspace they
 * are only agency_account_manager); a client_owner can delete their own.
 */
class OrganizationDeleteTest extends TestCase
{
    use RefreshDatabase;

    private Organization $agency;
    private Organization $client;
    private User $agencyBoss;      // super_admin in the agency workspace
    private User $agencyManager;   // agency_account_manager in the agency workspace (no delete)
    private User $clientOwner;     // client_owner of the client workspace

    protected function setUp(): void
    {
        parent::setUp();
        $provisioner = app(RoleProvisioner::class);

        $this->agency = Organization::factory()->create(['type' => 'agency']);
        $provisioner->provisionFor($this->agency);
        $this->agency->settings()->create([]);

        $this->client = Organization::factory()->create(['type' => 'real_estate_client']);
        $provisioner->provisionFor($this->client);
        $this->client->settings()->create([]);

        $member = function (Organization $org, string $email, string $role, bool $agencyStaff = false) use ($provisioner) {
            $user = User::create(['name' => $email, 'email' => $email, 'password' => bcrypt('password'), 'is_agency_staff' => $agencyStaff]);
            $org->users()->attach($user->id, ['status' => 'active', 'joined_at' => now()]);
            $provisioner->assign($org, $user, $role);
            return $user;
        };

        $this->agencyBoss = $member($this->agency, 'boss@test.pk', 'super_admin', true);
        $this->agencyManager = $member($this->agency, 'manager@test.pk', 'agency_account_manager', true);
        $this->clientOwner = $member($this->client, 'owner@test.pk', 'client_owner');
        // The agency boss is also attached to the client workspace the way
        // OrganizationController@store does it — as account manager only.
        $this->client->users()->attach($this->agencyBoss->id, ['status' => 'active', 'joined_at' => now()]);
        $provisioner->assign($this->client, $this->agencyBoss, 'agency_account_manager');
    }

    private function auth(User $user): array
    {
        auth()->forgetGuards();
        return ['Authorization' => 'Bearer ' . $user->createToken('t')->plainTextToken];
    }

    private function url(Organization $org): string
    {
        return "/api/v1/organizations/{$org->id}";
    }

    public function test_agency_admin_can_delete_a_client_workspace(): void
    {
        $res = $this->deleteJson($this->url($this->client), [], $this->auth($this->agencyBoss));
        $res->assertOk()->assertJsonPath('data.message', 'Client workspace deleted.');
        $this->assertSoftDeleted('organizations', ['id' => $this->client->id]);
        $this->assertDatabaseHas('audit_logs', [
            'organization_id' => $this->client->id, 'action' => 'organization.deleted',
        ]);
    }

    public function test_agency_staff_without_delete_permission_gets_403(): void
    {
        $res = $this->deleteJson($this->url($this->client), [], $this->auth($this->agencyManager));
        $res->assertForbidden();
        $this->assertNotSoftDeleted('organizations', ['id' => $this->client->id]);
    }

    public function test_client_owner_can_delete_their_own_workspace(): void
    {
        $res = $this->deleteJson($this->url($this->client), [], $this->auth($this->clientOwner));
        $res->assertOk();
        $this->assertSoftDeleted('organizations', ['id' => $this->client->id]);
    }

    public function test_an_agency_workspace_cannot_be_deleted(): void
    {
        $res = $this->deleteJson($this->url($this->agency), [], $this->auth($this->agencyBoss));
        $res->assertForbidden();
        $this->assertNotSoftDeleted('organizations', ['id' => $this->agency->id]);
    }

    public function test_unrelated_user_gets_403(): void
    {
        $other = Organization::factory()->create(['type' => 'real_estate_client']);
        app(RoleProvisioner::class)->provisionFor($other);
        $outsider = User::create(['name' => 'Out', 'email' => 'out@test.pk', 'password' => bcrypt('password')]);
        $other->users()->attach($outsider->id, ['status' => 'active', 'joined_at' => now()]);
        app(RoleProvisioner::class)->assign($other, $outsider, 'client_admin');

        $res = $this->deleteJson($this->url($this->client), [], $this->auth($outsider));
        $res->assertForbidden();
        $this->assertNotSoftDeleted('organizations', ['id' => $this->client->id]);
    }
}
