<?php

namespace Tests\Feature;

use App\Models\Entity;
use App\Models\User;
use App\Services\RoleAssignmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RfcSupportTest extends TestCase
{
    use RefreshDatabase;

    private function staff(string $role, string $entity = 'rfc-jordan'): User
    {
        $user = User::factory()->create(['registration_type' => 'staff', 'status' => 'active', 'password' => Hash::make('OriginalSecret1!')]);
        $team = Entity::where('code', $entity)->sole();
        $user->entities()->attach($team->id, ['status' => 'active', 'is_primary' => true]);
        app(RoleAssignmentService::class)->assignToEntity($user, $team, $role);

        return $user->fresh();
    }

    public function test_content_editor_adds_only_lookup_management_to_an_rfc_manager(): void
    {
        $this->refreshApplicationWithLocale('ar');
        $this->seed();
        $manager = $this->staff('rfc_admin');
        $rfc = $manager->primaryEntity();
        $assignments = app(RoleAssignmentService::class);
        $pages = ['filming-location-lookups', 'nationalities', 'work-release-lookups', 'form-lookups'];
        $store = route('admin.filming-location-lookups.governorates.store');
        $input = ['code' => 'test', 'name_en' => 'Test', 'name_ar' => 'اختبار'];

        $this->actingAs($manager);
        foreach ($pages as $page) {
            $this->get(route("admin.$page.index"))->assertForbidden();
        }
        $this->post($store, $input)->assertForbidden();

        $assignments->assignToEntity($manager, $rfc, 'rfc_content_editor');
        $this->actingAs($manager->fresh());
        $dashboard = $this->get(route('admin.dashboard'))->assertOk();
        foreach ($pages as $page) {
            $url = route("admin.$page.index");
            $dashboard->assertSee('href="'.$url.'"', false);
            $this->get($url)->assertOk();
        }
        foreach (['approval-routing', 'authority-escalations', 'integrations', 'users', 'groups'] as $page) {
            $url = route("admin.$page.index");
            $dashboard->assertDontSee('href="'.$url.'"', false);
            $this->get($url)->assertForbidden();
        }
        $this->post($store, $input)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseHas('governorates', $input);
        $this->post(route('admin.approval-routing.store'))->assertForbidden();
        $this->assertSame(['lookups.manage'], Role::findByName('rfc_content_editor')->permissions->pluck('name')->all());

        $assignments->removeFromEntity($manager, $rfc, 'rfc_content_editor');
        $this->actingAs($manager->fresh())->post($store, $input)->assertForbidden();
        $this->get(route('admin.reports.index'))->assertOk();
    }

    public function test_support_can_manage_only_unprivileged_rfc_staff(): void
    {
        $this->refreshApplicationWithLocale('ar');
        $this->seed();
        $support = $this->staff('rfc_it_support');
        $admin = $this->staff('super_admin', 'platform-administration');
        $shared = $this->staff('rfc_reviewer');
        $shared->entities()->attach($admin->primaryEntity()->id, ['status' => 'inactive']);
        $approver = $this->staff('rfc_approver');
        $this->actingAs($support)->get(route('dashboard'))->assertRedirect(route('rfc.staff.index'));
        $this->get(route('rfc.staff.create'))->assertOk()->assertSee('rfc_reviewer')->assertDontSee('rfc_approver');
        $data = ['name' => 'Intake Person', 'username' => 'staff.example', 'national_id' => '9900000001', 'phone' => '962790000001',
            'email' => 'staff@example.test', 'role' => 'rfc_intake_officer'];
        $this->post(route('rfc.staff.store'), $data)->assertSessionHasNoErrors()->assertRedirect(route('rfc.staff.index'));
        $member = User::where('username', $data['username'])->sole();
        $this->get(route('rfc.staff.index'))->assertOk()->assertSee($member->name)->assertDontSee($approver->name)->assertDontSee($shared->name);
        $this->get(route('rfc.staff.edit', $member->id))->assertOk();
        $change = ['name' => 'New name', 'role' => 'rfc_reviewer', 'status' => 'inactive'];
        $this->post(route('rfc.staff.update', $member->id), $change)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('inactive', $member->refresh()->status);
        $this->assertSame(['rfc_reviewer'], $member->roleNamesForEntity($support->primaryEntity())->all());
        foreach ([$admin, $approver, $shared, $support] as $protected) {
            $this->get(route('rfc.staff.edit', $protected->id))->assertNotFound();
            $this->post(route('rfc.staff.update', $protected->id), $change)->assertNotFound();
        }
        $this->post(route('rfc.staff.update', $member->id), $change + ['phone' => '123'])->assertForbidden();
        $this->post(route('rfc.staff.store'), $data + ['entity_id' => $admin->primaryEntity()->id])->assertForbidden();
        $this->post(route('rfc.staff.update', $member->id), ['role' => 'rfc_approver'] + $change)->assertSessionHasErrors('role');
        $this->post(route('rfc.staff.update', $member->id), ['status' => 'active'] + $change)->assertSessionHasNoErrors();
        $this->assertSame('active', $member->refresh()->status);
        Role::findByName('rfc_reviewer')->givePermissionTo('applications.approve');
        $this->get(route('rfc.staff.edit', $member->id))->assertNotFound();
    }

    public function test_support_cannot_enter_other_workspaces_or_grant_access(): void
    {
        $this->refreshApplicationWithLocale('ar');
        $this->seed();
        $support = $this->staff('rfc_it_support');
        $this->actingAs($support);
        foreach (['admin.dashboard', 'admin.users.index', 'admin.users.create', 'admin.applications.index', 'admin.approval-routing.index', 'admin.permits.index', 'admin.groups.index', 'admin.integrations.index'] as $route) {
            $this->get(route($route))->assertForbidden();
        }
        $this->post(route('admin.users.memberships.store', $support->id), ['roles' => ['super_admin']])->assertForbidden();
        $this->post(route('profile.contact.update'))->assertForbidden();
        $this->post(route('context.entity.update'))->assertForbidden();
        $this->get(route('rfc.staff.index'), ['X-Entity-Id' => '9999'])->assertForbidden();
        $this->get(route('staff.profile.show'))->assertOk();
        $this->actingAs($this->staff('rfc_reviewer'))->get(route('rfc.staff.index'))->assertForbidden();
    }

    public function test_staff_photo_works_without_a_resolved_temp_path_and_checks_dimensions(): void
    {
        $this->refreshApplicationWithLocale('ar');
        $this->seed();
        Storage::fake('local');
        $staff = $this->staff('rfc_reviewer');
        $this->actingAs($staff);
        $path = $staff->staffPhotoPath();
        $disk = Storage::disk('local');

        foreach (['jpg', 'png'] as $format) {
            $file = UploadedFile::fake()->image('avatar.'.$format, 2048, 64);
            $windowsUpload = new class($file->getPathname(), $file->getClientOriginalName(), null, null, true) extends UploadedFile
            {
                public function getRealPath(): string|false
                {
                    return false;
                }
            };
            $this->post(route('staff.profile.update'), ['name' => $staff->name, 'photo' => $windowsUpload])
                ->assertSessionHasNoErrors()->assertRedirect(route('staff.profile.show'));
            $saved = $disk->get($path);
            $this->assertSame([256, 256, IMAGETYPE_JPEG], array_slice(getimagesizefromstring($saved), 0, 3));
        }

        foreach ([[2049, 64], [64, 2049]] as [$width, $height]) {
            $this->post(route('staff.profile.update'), [
                'name' => 'Not saved',
                'photo' => UploadedFile::fake()->image('large.png', $width, $height),
            ])->assertSessionHasErrors('photo');
            $this->assertSame($saved, $disk->get($path));
            $this->assertNotSame('Not saved', $staff->fresh()->name);
        }
    }

    public function test_profile_is_personal_and_password_change_revokes_stale_access(): void
    {
        $this->refreshApplicationWithLocale('ar');
        $this->seed();
        Storage::fake('local');
        $owner = $this->staff('super_admin', 'platform-administration');
        $other = $this->staff('rfc_reviewer');
        $this->actingAs($owner)->get(route('staff.profile.show'))->assertOk()->assertSee(__('staff.photo'));
        $this->post(route('staff.profile.update'), ['name' => 'Personal', 'photo' => UploadedFile::fake()->image('me.png', 60, 40), 'user_id' => $other->id])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('Personal', $owner->refresh()->name);
        $this->get(route('staff.profile.image'))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->actingAs($other)->get(route('staff.profile.image', ['user_id' => $owner->id]))->assertNotFound();
        $this->actingAs($owner)->post(route('staff.profile.update'), ['name' => 'Personal', 'remove_photo' => 1])->assertSessionHasNoErrors();
        Storage::disk('local')->assertMissing($owner->staffPhotoPath());
        $pw = ['password' => 'Replacement2!', 'password_confirmation' => 'Replacement2!'];
        $this->post(route('staff.profile.password'), $pw + ['current_password' => 'wrong'])->assertSessionHasErrors('current_password');
        $token = Password::createToken($owner);
        DB::table('sessions')->insert(['id' => 'stale', 'user_id' => $owner->id, 'payload' => '', 'last_activity' => time()]);
        $this->post(route('staff.profile.password'), $pw + ['current_password' => 'OriginalSecret1!'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertTrue(Hash::check('Replacement2!', $owner->fresh()->password));
        $this->assertFalse(Password::tokenExists($owner, $token));
        $this->assertDatabaseMissing('sessions', ['id' => 'stale']);
    }
}
