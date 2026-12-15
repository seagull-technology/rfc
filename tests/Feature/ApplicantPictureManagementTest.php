<?php

namespace Tests\Feature;

use App\Models\Entity;
use App\Models\Group;
use App\Models\User;
use App\Support\EntityLogo;
use Database\Seeders\AccessControlSeeder;
use Database\Seeders\ApplicantPicturePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ApplicantPictureManagementTest extends TestCase
{
    use RefreshDatabase;

    private function bootPictureTest(string $locale = 'en'): void
    {
        $this->refreshApplicationWithLocale($locale);
        $this->seed(AccessControlSeeder::class);
        Storage::fake('local');
    }

    private function applicant(string $type = 'company'): Entity
    {
        return Entity::create([
            'group_id' => Group::where('code', $type === 'student' ? 'individuals' : 'organizations')->firstOrFail()->id,
            'code' => 'picture-'.$type,
            'name_en' => 'Picture '.$type,
            'name_ar' => 'اختبار الصورة',
            'registration_type' => $type,
            'status' => $type === 'student' ? 'pending_review' : 'active',
            'metadata' => ['description' => 'Keep me', 'registration_document_path' => 'registration-documents/proof.pdf'],
        ]);
    }

    private function staff(string $role): User
    {
        $user = User::where('username', str_starts_with($role, 'rfc_') ? 'rfc_owner' : 'superadmin')->firstOrFail();
        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($user->primaryEntity()->id);
        try {
            $user->syncRoles([$role]);
        } finally {
            $registrar->setPermissionsTeamId(null);
        }

        return $user->fresh();
    }

    public static function cases(): array
    {
        return [
            ['rfc_admin', 'company', 'ar'],
            ['platform_admin', 'student', 'en'],
            ['super_admin', 'ngo', 'ar'],
            ['rfc_admin', 'school', 'en'],
        ];
    }

    #[DataProvider('cases')]
    public function test_picture_controls_add_replace_and_remove_without_changing_registration(string $role, string $type, string $locale): void
    {
        $this->bootPictureTest($locale);
        $entity = $this->applicant($type);
        $original = $entity->metadata;
        $status = $entity->status;
        $show = route('admin.entities.show', $entity);
        $update = route('admin.entities.registration-logo.update', $entity);

        $this->actingAs($this->staff($role))->get($show)->assertOk()
            ->assertSee('id="registration-picture"', false)
            ->assertSeeText(__('app.admin.entities.add_picture'))
            ->assertDontSee('value="remove"', false);

        $this->post($update, [
            'picture_action' => 'replace',
            'logo_version' => EntityLogo::version($entity),
            'logo' => UploadedFile::fake()->image('first.png', 80, 80),
        ])->assertSessionHasNoErrors()->assertRedirect($show);

        $entity->refresh();
        $first = $entity->metadata['logo_path'];
        $firstUrl = EntityLogo::url($entity);
        $firstVersion = EntityLogo::version($entity);
        Storage::disk('local')->assertExists($first);
        $this->get($firstUrl)->assertOk()->assertHeader('content-type', 'image/png');
        $this->get($show)->assertOk()->assertSee($firstUrl, false)
            ->assertSeeText(__('app.admin.entities.replace_picture'))
            ->assertSeeText(__('app.admin.entities.confirm_remove_picture'));

        $this->post($update, [
            'picture_action' => 'replace',
            'logo_version' => $firstVersion,
            'logo' => UploadedFile::fake()->image('new.png', 96, 96),
        ])->assertSessionHasNoErrors()->assertRedirect($show);

        $entity->refresh();
        $second = $entity->metadata['logo_path'];
        $this->assertNotSame($firstUrl, EntityLogo::url($entity));
        $this->assertSame('new.png', $entity->metadata['logo_name']);
        Storage::disk('local')->assertMissing($first);
        $this->from($show)->post($update, ['picture_action' => 'remove', 'logo_version' => $firstVersion])
            ->assertSessionHasErrors('logo');
        Storage::disk('local')->assertExists($second);
        $this->assertSame($second, $entity->fresh()->metadata['logo_path']);

        $this->post($update, ['picture_action' => 'remove', 'logo_version' => EntityLogo::version($entity)])
            ->assertSessionHasNoErrors()->assertRedirect($show);
        $entity->refresh();
        Storage::disk('local')->assertMissing($second);
        $this->assertSame($original, $entity->metadata);
        $this->assertSame($status, $entity->status);
        $this->assertSame(asset('images/organization-placeholder.svg'), EntityLogo::url($entity));
        $this->get(route('entities.logo', $entity))->assertNotFound();
    }

    public function test_user_page_links_to_shared_registration_picture_and_invalid_uploads_keep_the_original(): void
    {
        $this->bootPictureTest();
        $entity = $this->applicant();
        $path = 'registration-logos/company/current.png';
        Storage::disk('local')->put($path, 'original');
        $entity->update(['metadata' => ['logo_path' => $path]]);
        $owner = User::factory()->create(['status' => 'active', 'registration_type' => 'company']);
        $owner->entities()->attach($entity, ['is_primary' => true, 'status' => 'active']);
        $this->actingAs($this->staff('super_admin'))->get(route('admin.users.show', $owner))
            ->assertOk()->assertSee(route('admin.entities.show', $entity).'#registration-picture', false);

        foreach ([null, UploadedFile::fake()->image('bad.jpg'), UploadedFile::fake()->image('big.png')->size(2049)] as $file) {
            $this->post(route('admin.entities.registration-logo.update', $entity), [
                'picture_action' => 'replace',
                'logo_version' => EntityLogo::version($entity),
                'logo' => $file,
            ])->assertSessionHasErrors('logo');
        }

        $this->assertSame(['logo_path' => $path], $entity->fresh()->metadata);
        $this->assertSame('original', Storage::disk('local')->get($path));
    }

    public function test_entity_management_alone_does_not_grant_picture_access(): void
    {
        $this->bootPictureTest();
        $entity = $this->applicant();
        Role::findByName('rfc_admin')->revokePermissionTo('entities.manage-logo');
        $this->actingAs($this->staff('rfc_admin'))->get(route('admin.entities.show', $entity))
            ->assertOk()->assertDontSee('id="registration-picture"', false);

        $this->post(route('admin.entities.registration-logo.update', $entity), [
            'picture_action' => 'replace',
            'logo_version' => EntityLogo::version($entity),
            'logo' => UploadedFile::fake()->image('forbidden.png'),
        ])->assertForbidden();
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame($entity->metadata, $entity->fresh()->metadata);
    }

    public function test_internal_authority_and_deleted_records_are_out_of_scope(): void
    {
        $this->bootPictureTest();
        $this->actingAs($this->staff('super_admin'));
        $targets = Entity::whereHas('group', fn ($q) => $q->whereIn('code', ['rfc', 'admins', 'authorities']))
            ->get()->unique('group_id');
        $this->assertCount(3, $targets);
        foreach ($targets as $target) {
            $this->get(route('admin.entities.show', $target))->assertOk()->assertDontSee('id="registration-picture"', false);
            $this->post(route('admin.entities.registration-logo.update', $target), [
                'picture_action' => 'remove', 'logo_version' => EntityLogo::version($target),
            ])->assertForbidden();
        }

        $deleted = $this->applicant();
        $deleted->delete();
        $this->post(route('admin.entities.registration-logo.update', $deleted), [
            'picture_action' => 'remove', 'logo_version' => EntityLogo::version($deleted),
        ])->assertNotFound();
    }

    public function test_failed_entity_save_keeps_the_previous_picture_and_cleans_up_the_new_upload(): void
    {
        $this->bootPictureTest();
        $entity = $this->applicant();
        $path = 'registration-logos/company/old.png';
        Storage::disk('local')->put($path, 'original');
        $entity->update(['metadata' => ['logo_path' => $path]]);
        Entity::saving(fn (Entity $record) => ! $record->is($entity));

        $this->actingAs($this->staff('platform_admin'))->post(route('admin.entities.registration-logo.update', $entity), [
            'picture_action' => 'replace',
            'logo_version' => EntityLogo::version($entity),
            'logo' => UploadedFile::fake()->image('new.png'),
        ])->assertSessionHasErrors('logo');

        $this->assertSame($path, $entity->fresh()->metadata['logo_path']);
        $this->assertSame([$path], Storage::disk('local')->allFiles());
        $this->assertSame('original', Storage::disk('local')->get($path));
    }

    public function test_removal_does_not_delete_another_records_picture_or_a_registration_document(): void
    {
        $this->bootPictureTest();
        $entity = $this->applicant();
        $shared = 'registration-logos/company/shared.png';
        $this->applicant('ngo')->update(['metadata' => ['logo_path' => $shared]]);
        $this->actingAs($this->staff('rfc_admin'));

        foreach ([$shared, 'registration-documents/company/proof.pdf'] as $path) {
            Storage::disk('local')->put($path, 'protected');
            $entity->update(['metadata' => ['logo_path' => $path]]);
            $this->post(route('admin.entities.registration-logo.update', $entity), [
                'picture_action' => 'remove', 'logo_version' => EntityLogo::version($entity),
            ])->assertSessionHasNoErrors();
            $this->assertArrayNotHasKey('logo_path', $entity->refresh()->metadata);
            Storage::disk('local')->assertExists($path);
        }
    }

    public function test_existing_installation_grant_is_additive_and_limited_to_the_three_management_roles(): void
    {
        $this->bootPictureTest();
        $expected = ['platform_admin', 'rfc_admin', 'super_admin'];
        $roles = fn () => Role::permission('entities.manage-logo')->orderBy('name')->pluck('name')->all();
        $this->assertSame($expected, $roles());
        $role = Role::findByName('rfc_admin');
        $role->revokePermissionTo(['entities.manage-logo', 'entities.manage']);
        $this->seed(ApplicantPicturePermissionSeeder::class);
        $this->seed(ApplicantPicturePermissionSeeder::class);
        $this->assertSame($expected, $roles());
        $this->assertFalse($role->fresh()->hasPermissionTo('entities.manage'));
    }
}
