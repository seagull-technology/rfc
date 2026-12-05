<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\ApprovalRoutingRule;
use App\Models\Entity;
use App\Models\FormLookupOption;
use App\Models\User;
use App\Services\ApprovalRoutingService;
use App\Support\ApplicationWorkflowRegistry;
use Database\Seeders\AccessControlSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AccessControlFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_seeding_installs_reference_data_without_provisioning_logins(): void
    {
        $this->seed();
        $this->seed();

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('model_has_roles', 0);
        $this->assertDatabaseCount('entities', 33);
        $this->assertDatabaseHas('entities', ['code' => 'rfc-jordan', 'status' => 'active']);
        $this->assertDatabaseCount('approval_routing_rules', 0);
        $this->assertDatabaseCount('entity_form_lookup_option', 0);
        $this->assertSame([], ApplicationWorkflowRegistry::approvalAuthorityMap());
        $this->assertCount(0, app(ApprovalRoutingService::class)->routesForApplication(new Application));
    }

    public function test_reference_seeding_preserves_manually_configured_routes_and_entity_settings(): void
    {
        $this->seed();
        $entity = Entity::where('code', 'public-security-directorate')->firstOrFail();
        $entity->update(['metadata' => ['authority_sla' => ['response_time_days' => 3]]]);
        $option = FormLookupOption::where('code', 'road_closures')->firstOrFail();
        $entity->locationSupportRequirements()->attach($option->id);
        $rule = ApprovalRoutingRule::create([
            'request_type' => 'application',
            'name' => 'Manual approval',
            'approval_code' => 'public_security',
            'target_entity_id' => $entity->id,
            'priority' => 10,
            'conditions' => ['work_categories' => ['short_film']],
            'is_active' => true,
        ]);

        $this->seed();

        $this->assertDatabaseCount('approval_routing_rules', 1);
        $this->assertDatabaseCount('entity_form_lookup_option', 1);
        $this->assertSame(3, $entity->fresh()->authorityResponseTimeDays());
        $this->assertSame(['public_security'], ApplicationWorkflowRegistry::approvalCodesForEntity($entity));
        $application = new Application(['work_category' => 'short_film']);
        $this->assertSame($rule->id, app(ApprovalRoutingService::class)->routesForApplication($application)->sole()['approval_routing_rule_id']);
    }

    public function test_access_control_seed_creates_core_groups_entities_and_roles(): void
    {
        $this->seed(AccessControlSeeder::class);

        $this->assertDatabaseHas('groups', [
            'code' => 'authorities',
        ]);

        $this->assertDatabaseHas('groups', [
            'code' => 'rfc',
        ]);

        $this->assertDatabaseHas('entities', [
            'code' => 'rfc-jordan',
        ]);

        $this->assertDatabaseHas('entities', [
            'code' => 'ministry-of-interior',
        ]);

        $this->assertDatabaseHas('users', [
            'email' => 'superadmin@rfc.local',
            'username' => 'superadmin',
        ]);

        $role = Role::query()->where('name', 'authority_approver')->firstOrFail();

        $this->assertDatabaseHas('group_role', [
            'role_id' => $role->getKey(),
        ]);

        $this->assertInstanceOf(User::class, User::query()->where('email', 'superadmin@rfc.local')->first());
    }

    public function test_rfc_approver_role_receives_expected_permissions(): void
    {
        $this->seed(AccessControlSeeder::class);

        $role = Role::query()->where('name', 'rfc_approver')->firstOrFail();

        $this->assertTrue($role->hasPermissionTo('applications.approve'));
        $this->assertTrue($role->hasPermissionTo('applications.reject'));
        $this->assertTrue($role->hasPermissionTo('permits.issue'));
        $this->assertFalse($role->hasPermissionTo('users.manage'));
    }
}
