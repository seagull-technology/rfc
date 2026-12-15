<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\ApplicationAuthorityApproval;
use App\Models\ApplicationWrapReport;
use App\Models\ApprovalRoutingRule;
use App\Models\Entity;
use App\Models\FilmingLocationType;
use App\Models\FormLookupOption;
use App\Models\Governorate;
use App\Models\Group;
use App\Models\Nationality;
use App\Models\NotificationLog;
use App\Models\ReleaseMethod;
use App\Models\ScoutingRequest;
use App\Models\User;
use App\Models\WorkCategory;
use App\Notifications\Channels\SmsNotificationChannel;
use App\Notifications\InboxMessageNotification;
use App\Notifications\RegistrationApprovedNotification;
use App\Notifications\RegistrationCompletionRequestedNotification;
use App\Support\ProfileChangeRequests;
use Database\Seeders\AccessControlSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AdminPanelTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeded_super_admin_is_redirected_to_admin_dashboard(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();

        $response = $this->actingAs($admin)->get(route('dashboard'));

        $response->assertRedirect(route('admin.dashboard'));
    }

    public function test_seeded_rfc_owner_is_redirected_to_admin_dashboard(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $rfcOwner = User::query()->where('email', 'ref@ref.test')->firstOrFail();
        $rfcEntity = Entity::query()->where('code', 'rfc-jordan')->firstOrFail();

        $this->assertSame('staff', $rfcOwner->registration_type);
        $this->assertTrue($rfcOwner->entities()->whereKey($rfcEntity->getKey())->exists());
        $this->assertTrue($rfcOwner->canAccessAdminPanel($rfcEntity));

        app(PermissionRegistrar::class)->setPermissionsTeamId($rfcEntity->getKey());
        $this->assertTrue($rfcOwner->hasRole('rfc_admin'));
        $this->assertTrue($rfcOwner->hasRole('rfc_reviewer'));
        $this->assertTrue($rfcOwner->hasRole('rfc_approver'));
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);

        $response = $this->actingAs($rfcOwner)->get(route('dashboard'));

        $response->assertRedirect(route('admin.dashboard'));

        $dashboardResponse = $this->actingAs($rfcOwner)->get(route('admin.dashboard'));

        $dashboardResponse
            ->assertOk()
            ->assertSeeText('Royal Film Commission - Jordan')
            ->assertDontSee('href="'.route('admin.permits.index').'"', false)
            ->assertSee('href="'.route('admin.reports.index').'"', false)
            ->assertSee('dashboard-demo2-shell', false);

        $this->get(route('admin.reports.index'))->assertOk();
        $this->assertTrue($rfcOwner->canForEntity($rfcEntity, 'permits.issue'));
    }

    public function test_seeded_super_admin_can_open_admin_dashboard(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();

        $response = $this->actingAs($admin)->get(route('admin.dashboard'));

        $response
            ->assertOk()
            ->assertSeeText('Dashboard')
            ->assertSeeText('Platform Administration')
            ->assertSee('href="'.route('admin.permits.index').'"', false)
            ->assertSee('href="'.route('admin.reports.index').'"', false)
            ->assertSee('admin-dashboard-table-scroll', false)
            ->assertSee('dashboard-demo2-shell', false)
            ->assertDontSee('workflow-queue-table', false)
            ->assertSee('admin-recent-requests-table', false)
            ->assertSee('.sidebar[data-sidebar="responsive"].sidebar-mobile-open', false)
            ->assertSee('js/sidebar.js?v=5.4.5', false)
            ->assertSee('data-toggle="data-table"', false);
    }

    public function test_super_admin_can_open_notification_center_and_export_delivery_logs(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $recipient = User::factory()->create([
            'name' => 'Notification Recipient',
            'email' => 'recipient@example.test',
            'phone' => '0795551234',
        ]);

        foreach (range(1, 22) as $index) {
            NotificationLog::query()->create([
                'notification_type' => 'manual',
                'type_key' => 'application_status_changed',
                'channel' => 'system',
                'status' => 'sent',
                'recipient_name' => 'Pagination Recipient '.$index,
                'title' => 'Pagination Notification '.$index,
            ]);
        }

        $recipient->notify(new InboxMessageNotification(
            typeKey: 'application_status_changed',
            title: 'Notification Center Smoke',
            body: 'This should be logged across all configured delivery channels.',
            routeName: 'dashboard',
        ));

        $dashboardLog = NotificationLog::query()
            ->where('recipient_email', 'recipient@example.test')
            ->where('type_key', 'application_status_changed')
            ->where('channel', 'database')
            ->firstOrFail();

        $entity = Entity::query()->where('code', 'rfc-jordan')->firstOrFail();
        $recipient->notify(new RegistrationApprovedNotification($entity));
        $entityLog = NotificationLog::query()
            ->where('recipient_email', 'recipient@example.test')
            ->where('type_key', 'registration_approved')
            ->where('channel', 'database')
            ->firstOrFail();

        $this->assertSame(3, NotificationLog::query()
            ->where('recipient_email', 'recipient@example.test')
            ->where('type_key', 'application_status_changed')
            ->count());

        $this->assertDatabaseHas('notification_logs', [
            'recipient_email' => 'recipient@example.test',
            'channel' => 'database',
            'status' => 'sent',
        ]);
        $this->assertDatabaseHas('notification_logs', [
            'recipient_email' => 'recipient@example.test',
            'channel' => 'mail',
            'status' => 'sent',
        ]);
        $this->assertDatabaseHas('notification_logs', [
            'recipient_email' => 'recipient@example.test',
            'channel' => 'sms',
            'status' => 'sent',
        ]);

        $this
            ->actingAs($admin)
            ->get(route('admin.notification-center.index'))
            ->assertOk()
            ->assertSeeText('Notification Center')
            ->assertSeeText('Notification Center Smoke')
            ->assertSeeText('OTP/SMS')
            ->assertSee('notification-center-pagination', false)
            ->assertSee('page-item', false)
            ->assertDontSee('w-5 h-5', false);

        $this
            ->actingAs($admin)
            ->get(route('admin.notification-center.open', $dashboardLog))
            ->assertRedirect(route('admin.dashboard'));

        $this
            ->actingAs($admin)
            ->get(route('admin.notification-center.open', $entityLog))
            ->assertRedirect(route('admin.entities.show', $entity));

        $entityLog->forceFill(['context_id' => 999999])->save();

        $this
            ->actingAs($admin)
            ->get(route('admin.notification-center.open', $entityLog))
            ->assertRedirect(route('admin.notification-center.index'))
            ->assertSessionHas('status', 'The record related to this notification is no longer available.');

        $this
            ->actingAs($admin)
            ->get(route('admin.notification-center.export'))
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');
    }

    public function test_super_admin_can_manage_nationality_lookup_values(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();

        $this
            ->actingAs($admin)
            ->get(route('admin.nationalities.index'))
            ->assertOk()
            ->assertSeeText('Nationality Lookups')
            ->assertSee('value="Jordanian"', false)
            ->assertSee('egyptian', false);

        $this
            ->actingAs($admin)
            ->post(route('admin.nationalities.store'), [
                'code' => 'test nationality',
                'name_en' => 'Test Nationality',
                'name_ar' => 'جنسية اختبار',
                'sort_order' => 44,
                'is_active' => '1',
                'available_for_project' => '1',
                'available_for_director' => '1',
                'available_for_international_producer' => '1',
            ])
            ->assertRedirect(route('admin.nationalities.index'));

        $nationality = Nationality::query()->where('code', 'test_nationality')->firstOrFail();

        $this->assertTrue($nationality->available_for_project);
        $this->assertTrue($nationality->available_for_director);

        $this
            ->actingAs($admin)
            ->post(route('admin.nationalities.update', $nationality), [
                'name_en' => 'Updated Test Nationality',
                'name_ar' => 'جنسية اختبار محدثة',
                'sort_order' => 45,
                'is_active' => '0',
                'available_for_project' => '1',
                'available_for_director' => '0',
                'available_for_international_producer' => '1',
            ])
            ->assertRedirect(route('admin.nationalities.index'));

        $nationality->refresh();

        $this->assertSame('Updated Test Nationality', $nationality->name_en);
        $this->assertFalse($nationality->is_active);
        $this->assertTrue($nationality->available_for_project);
        $this->assertFalse($nationality->available_for_director);

        $this
            ->actingAs($admin)
            ->post(route('admin.nationalities.status', $nationality), [
                'is_active' => '1',
            ])
            ->assertRedirect(route('admin.nationalities.index'));

        $this->assertTrue($nationality->refresh()->is_active);
    }

    public function test_super_admin_can_manage_filming_location_lookup_values(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();

        $this
            ->actingAs($admin)
            ->get(route('admin.filming-location-lookups.index'))
            ->assertOk()
            ->assertSeeText('Filming Location Lookups')
            ->assertSee('value="Amman"', false)
            ->assertSee('public_locations', false);

        $this
            ->actingAs($admin)
            ->post(route('admin.filming-location-lookups.governorates.store'), [
                'code' => 'test governorate',
                'name_en' => 'Test Governorate',
                'name_ar' => 'محافظة اختبار',
                'sort_order' => 130,
                'is_active' => '1',
            ])
            ->assertRedirect(route('admin.filming-location-lookups.index'));

        $governorate = Governorate::query()->where('code', 'test_governorate')->firstOrFail();

        $this
            ->actingAs($admin)
            ->post(route('admin.filming-location-lookups.location-types.store'), [
                'code' => 'test location type',
                'name_en' => 'Test Location Type',
                'name_ar' => 'نوع موقع اختبار',
                'sort_order' => 140,
                'approval_days' => 14,
                'is_active' => '1',
                'governorates' => ['amman', 'test_governorate'],
            ])
            ->assertRedirect(route('admin.filming-location-lookups.index'));

        $locationType = FilmingLocationType::query()
            ->where('code', 'test_location_type')
            ->firstOrFail();

        $this->assertTrue($locationType->governorates()->where('code', 'test_governorate')->exists());
        $this->assertSame(14, $locationType->approval_days);

        $this
            ->actingAs($admin)
            ->post(route('admin.filming-location-lookups.location-types.update', $locationType), [
                'name_en' => 'Updated Test Location Type',
                'name_ar' => 'نوع موقع اختبار محدث',
                'sort_order' => 145,
                'approval_days' => 21,
                'is_active' => '0',
                'governorates' => ['amman'],
            ])
            ->assertRedirect(route('admin.filming-location-lookups.index'));

        $locationType->refresh();

        $this->assertSame('Updated Test Location Type', $locationType->name_en);
        $this->assertSame(21, $locationType->approval_days);
        $this->assertFalse($locationType->is_active);
        $this->assertFalse($locationType->governorates()->whereKey($governorate->getKey())->exists());
        $this->assertTrue($locationType->governorates()->where('code', 'amman')->exists());

        $this
            ->actingAs($admin)
            ->post(route('admin.filming-location-lookups.location-types.status', $locationType), [
                'is_active' => '1',
            ])
            ->assertRedirect(route('admin.filming-location-lookups.index'));

        $this->assertTrue($locationType->refresh()->is_active);
    }

    public function test_super_admin_can_manage_work_and_release_lookup_values(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();

        $this
            ->actingAs($admin)
            ->get(route('admin.work-release-lookups.index'))
            ->assertOk()
            ->assertSeeText('Work and Release Lookups')
            ->assertSee('feature_film', false)
            ->assertSee('cinema', false);

        $this
            ->actingAs($admin)
            ->post(route('admin.work-release-lookups.work-categories.store'), [
                'code' => 'test work type',
                'name_en' => 'Test Work Type',
                'name_ar' => 'نوع عمل اختبار',
                'work_summary_min_words' => 275,
                'sort_order' => 130,
                'is_active' => '1',
            ])
            ->assertRedirect(route('admin.work-release-lookups.index'));

        $workCategory = WorkCategory::query()->where('code', 'test_work_type')->firstOrFail();
        $this->assertSame(275, $workCategory->workSummaryMinWords());

        $this
            ->actingAs($admin)
            ->post(route('admin.work-release-lookups.work-categories.update', $workCategory), [
                'name_en' => 'Updated Test Work Type',
                'name_ar' => 'نوع عمل اختبار محدث',
                'work_summary_min_words' => 325,
                'sort_order' => 135,
                'is_active' => '0',
            ])
            ->assertRedirect(route('admin.work-release-lookups.index'));

        $this->assertSame('Updated Test Work Type', $workCategory->refresh()->name_en);
        $this->assertSame(325, $workCategory->workSummaryMinWords());
        $this->assertFalse($workCategory->is_active);

        $this
            ->actingAs($admin)
            ->post(route('admin.work-release-lookups.release-methods.store'), [
                'code' => 'test release method',
                'name_en' => 'Test Release Method',
                'name_ar' => 'طريقة عرض اختبار',
                'sort_order' => 140,
                'is_active' => '1',
            ])
            ->assertRedirect(route('admin.work-release-lookups.index'));

        $releaseMethod = ReleaseMethod::query()->where('code', 'test_release_method')->firstOrFail();

        $this
            ->actingAs($admin)
            ->post(route('admin.work-release-lookups.release-methods.status', $releaseMethod), [
                'is_active' => '0',
            ])
            ->assertRedirect(route('admin.work-release-lookups.index'));

        $this->assertFalse($releaseMethod->refresh()->is_active);
    }

    public function test_super_admin_can_manage_form_lookup_values(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();

        $this
            ->actingAs($admin)
            ->get(route('admin.form-lookups.index'))
            ->assertOk()
            ->assertSeeText('Form Lookups')
            ->assertSee('camera_equipment', false)
            ->assertSee('queen_alia_international_airport', false);

        $this
            ->actingAs($admin)
            ->post(route('admin.form-lookups.store'), [
                'type' => FormLookupOption::TYPE_EQUIPMENT_CATEGORY,
                'code' => 'test category',
                'name_en' => 'Test Category',
                'name_ar' => 'تصنيف اختبار',
                'sort_order' => 190,
                'is_active' => '1',
            ])
            ->assertRedirect(route('admin.form-lookups.index', ['type' => FormLookupOption::TYPE_EQUIPMENT_CATEGORY]));

        $option = FormLookupOption::query()
            ->where('type', FormLookupOption::TYPE_EQUIPMENT_CATEGORY)
            ->where('code', 'test_category')
            ->firstOrFail();

        $this
            ->actingAs($admin)
            ->post(route('admin.form-lookups.update', $option), [
                'type' => FormLookupOption::TYPE_EQUIPMENT_CATEGORY,
                'code' => 'test_category',
                'name_en' => 'Updated Test Category',
                'name_ar' => 'تصنيف اختبار محدث',
                'sort_order' => 195,
                'is_active' => '0',
            ])
            ->assertRedirect(route('admin.form-lookups.index', ['type' => FormLookupOption::TYPE_EQUIPMENT_CATEGORY]));

        $this->assertSame('Updated Test Category', $option->refresh()->name_en);
        $this->assertFalse($option->is_active);

        $this
            ->actingAs($admin)
            ->post(route('admin.form-lookups.status', $option), [
                'type' => FormLookupOption::TYPE_EQUIPMENT_CATEGORY,
                'is_active' => '1',
            ])
            ->assertRedirect(route('admin.form-lookups.index', ['type' => FormLookupOption::TYPE_EQUIPMENT_CATEGORY]));

        $this->assertTrue($option->refresh()->is_active);
    }

    public function test_super_admin_can_assign_location_support_requirement_to_authorities(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $publicSecurity = Entity::query()->where('code', 'public-security-directorate')->firstOrFail();
        $environment = Entity::query()->where('code', 'royal-society-for-the-conservation-of-nature')->firstOrFail();

        $this
            ->actingAs($admin)
            ->post(route('admin.form-lookups.store'), [
                'type' => FormLookupOption::TYPE_SPECIAL_LOCATION_REQUIREMENT,
                'code' => 'protected habitat coordination',
                'name_en' => 'Protected habitat coordination',
                'name_ar' => 'تنسيق مواقع الموائل المحمية',
                'notes_prompt_en' => 'Describe the protected habitat support in full detail.',
                'notes_prompt_ar' => 'يرجى وصف دعم موقع الموائل المحمية بكامل التفاصيل.',
                'entity_ids' => [$publicSecurity->getKey(), $environment->getKey()],
                'sort_order' => 210,
                'is_active' => '1',
            ])
            ->assertRedirect(route('admin.form-lookups.index', [
                'type' => FormLookupOption::TYPE_SPECIAL_LOCATION_REQUIREMENT,
            ]));

        $option = FormLookupOption::query()
            ->where('type', FormLookupOption::TYPE_SPECIAL_LOCATION_REQUIREMENT)
            ->where('code', 'protected_habitat_coordination')
            ->firstOrFail();

        $this->assertEqualsCanonicalizing(
            [$publicSecurity->getKey(), $environment->getKey()],
            $option->entities()->pluck('entities.id')->all(),
        );
        $this->assertSame(
            'Describe the protected habitat support in full detail.',
            data_get($option->metadata, 'notes_prompt_en'),
        );

        $this
            ->actingAs($admin)
            ->post(route('admin.form-lookups.update', $option), [
                'type' => FormLookupOption::TYPE_SPECIAL_LOCATION_REQUIREMENT,
                'code' => 'protected_habitat_coordination',
                'name_en' => 'Protected habitat coordination',
                'name_ar' => 'تنسيق مواقع الموائل المحمية',
                'notes_prompt_en' => 'Updated support details are required.',
                'notes_prompt_ar' => 'تفاصيل الدعم المحدثة مطلوبة.',
                'entity_ids' => [$environment->getKey()],
                'sort_order' => 210,
                'is_active' => '1',
            ])
            ->assertRedirect(route('admin.form-lookups.index', [
                'type' => FormLookupOption::TYPE_SPECIAL_LOCATION_REQUIREMENT,
            ]));

        $this->assertSame(
            [$environment->getKey()],
            $option->refresh()->entities()->pluck('entities.id')->all(),
        );
        $this->assertSame('Updated support details are required.', $option->notesPrompt('en'));
    }

    public function test_admin_dashboard_handles_pending_registration_review_queue_with_notifications_dropdown(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $group = Group::query()->where('code', 'organizations')->firstOrFail();

        Entity::query()->create([
            'group_id' => $group->getKey(),
            'code' => 'dashboard-review-queue',
            'name_en' => 'Dashboard Review Queue Company',
            'name_ar' => 'شركة مراجعة لوحة التحكم',
            'registration_no' => 'DASH-REV-001',
            'registration_type' => 'company',
            'status' => 'pending_review',
            'email' => 'dashboard-review@example.com',
            'phone' => '065551313',
        ]);

        $response = $this->actingAs($admin)->get(route('admin.dashboard'));

        $response
            ->assertOk()
            ->assertSee('all-notification', false);
    }

    public function test_admin_dashboard_profile_dropdown_contains_shared_profile_route(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();

        $response = $this->actingAs($admin)->get(route('admin.dashboard'));

        $response
            ->assertOk()
            ->assertSee('href="'.route('admin.dashboard').'"', false)
            ->assertDontSee('href="'.route('profile.show').'"', false)
            ->assertDontSee('href="'.route('profile.show', ['variant' => 'foreign_producer']).'"', false);
    }

    public function test_organization_dashboard_profile_dropdown_only_shows_organization_profile(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $group = Group::query()->where('code', 'organizations')->firstOrFail();

        $entity = Entity::query()->create([
            'group_id' => $group->getKey(),
            'code' => 'dropdown-org',
            'name_en' => 'Dropdown Org',
            'name_ar' => 'جهة القائمة',
            'registration_no' => 'DROP-100',
            'registration_type' => 'company',
            'status' => 'active',
            'email' => 'dropdown-org@example.com',
            'phone' => '065551010',
        ]);

        $user = User::query()->create([
            'name' => 'Dropdown Org User',
            'username' => 'dropdown_org_user',
            'email' => 'dropdown-org-user@example.com',
            'national_id' => '7711223344',
            'phone' => '0791010101',
            'registration_type' => 'company',
            'status' => 'active',
            'password' => Hash::make('Password@123'),
        ]);

        $entity->users()->attach($user->getKey(), [
            'is_primary' => true,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        $response = $this
            ->withSession(['current_entity_id' => $entity->getKey()])
            ->actingAs($user)
            ->get(route('dashboard'));

        $response
            ->assertOk()
            ->assertSee('href="'.route('profile.show').'"', false)
            ->assertDontSee('href="'.route('profile.show', ['variant' => 'foreign_producer']).'"', false)
            ->assertDontSee('href="'.route('admin.dashboard').'"', false);
    }

    public function test_seeded_super_admin_can_export_admin_dashboard_summary(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();

        $response = $this->actingAs($admin)->get(route('admin.reports.export'));

        $response->assertOk();
        $content = $response->streamedContent();

        $this->assertStringContainsString('metrics', $content);
        $this->assertStringContainsString('Roles & permissions', $content);
    }

    public function test_super_admin_dashboard_shows_operational_production_kpis(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $this->createReportableApplication();

        $response = $this
            ->actingAs($admin)
            ->get(route('admin.dashboard'));

        $response
            ->assertOk()
            ->assertSeeText('Operational Production KPIs')
            ->assertSeeText('Received applications')
            ->assertSeeText('Pending applications')
            ->assertSeeText('Active production shoots')
            ->assertSeeText('Approvals tracker')
            ->assertSeeText('Governorate activity map')
            ->assertSeeText('Open full reports')
            ->assertSeeText('Desert Dreams Analytics')
            ->assertSeeText('Amman')
            ->assertSee('operational-governorate-row', false);
    }

    public function test_super_admin_can_open_reports_analytics_page(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $this->createReportableApplication();

        $response = $this
            ->actingAs($admin)
            ->get(route('admin.reports.index', [
                'governorate' => 'amman',
                'production_scope' => 'local',
            ]));

        $response
            ->assertOk()
            ->assertSeeText('Reports & Analytics')
            ->assertSeeText('Applications by production type')
            ->assertSeeText('Spend by governorate')
            ->assertSeeText('Application drill-down')
            ->assertSeeText('Location drill-down')
            ->assertSeeText('Desert Dreams Analytics')
            ->assertSeeText('Public locations')
            ->assertSeeText('80,000.00 JOD')
            ->assertSee('report-chart-production-types', false)
            ->assertDontSee('operational-governorate-row', false);

        $analysisResponse = $this
            ->actingAs($admin)
            ->get(route('admin.reports.index', [
                'report' => 'analysis',
                'governorate' => 'amman',
                'production_scope' => 'local',
            ]));

        $analysisResponse
            ->assertOk()
            ->assertSeeText('Cross-analysis')
            ->assertSeeText('Production type by local / foreign')
            ->assertSeeText('Locations by governorate and location type')
            ->assertSeeText('Desert Dreams Analytics');
    }

    public function test_super_admin_can_export_filtered_report_dataset(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $this->createReportableApplication();

        $response = $this
            ->actingAs($admin)
            ->get(route('admin.reports.analytics-export', [
                'dataset' => 'locations',
                'governorate' => 'amman',
            ]));

        $response->assertOk();

        $content = $response->streamedContent();

        $this->assertStringContainsString('Desert Dreams Analytics', $content);
        $this->assertStringContainsString('Amman', $content);
        $this->assertStringContainsString('Citadel', $content);
        $this->assertStringNotContainsString('Irbid University', $content);

        $allResponse = $this
            ->actingAs($admin)
            ->get(route('admin.reports.analytics-export', [
                'dataset' => 'all',
                'governorate' => 'amman',
            ]));

        $allContent = $allResponse->streamedContent();

        $this->assertStringContainsString('Dataset', $allContent);
        $this->assertStringContainsString('Desert Dreams Analytics', $allContent);
        $this->assertStringContainsString('Cross-analysis CSV', $allContent);

        $crossResponse = $this
            ->actingAs($admin)
            ->get(route('admin.reports.analytics-export', [
                'dataset' => 'cross_analysis',
                'governorate' => 'amman',
            ]));

        $crossContent = $crossResponse->streamedContent();

        $this->assertStringContainsString('Matrix', $crossContent);
        $this->assertStringContainsString('Production type by local / foreign', $crossContent);
        $this->assertStringContainsString('Locations by governorate and location type', $crossContent);
    }

    public function test_rfc_reviewer_is_redirected_to_internal_dashboard_and_sees_only_allowed_menu_items(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $entity = Entity::query()->where('code', 'rfc-jordan')->firstOrFail();

        $user = User::query()->create([
            'name' => 'RFC Reviewer',
            'username' => 'rfc_reviewer_panel',
            'email' => 'rfc.reviewer.panel@example.com',
            'national_id' => '7755443322',
            'phone' => '0791116655',
            'status' => 'active',
            'registration_type' => 'staff',
            'password' => Hash::make('password123'),
        ]);

        $entity->users()->attach($user->getKey(), [
            'is_primary' => true,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        app(PermissionRegistrar::class)->setPermissionsTeamId($entity->getKey());
        $user->assignRole('rfc_reviewer');
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);

        $dashboardRedirect = $this
            ->withSession(['current_entity_id' => $entity->getKey()])
            ->actingAs($user)
            ->get(route('dashboard'));

        $dashboardRedirect->assertRedirect(route('admin.dashboard'));

        $response = $this
            ->withSession(['current_entity_id' => $entity->getKey()])
            ->actingAs($user)
            ->get(route('admin.dashboard'));

        $response
            ->assertOk()
            ->assertSeeText(__('app.admin.navigation.applications'))
            ->assertSeeText(__('app.admin.navigation.scouting_requests'))
            ->assertSeeText(__('app.admin.navigation.contact_center'))
            ->assertDontSee('href="'.route('admin.permits.index').'"', false)
            ->assertDontSee('href="'.route('admin.reports.index').'"', false)
            ->assertSeeText(__('app.admin.dashboard.title'))
            ->assertSeeText(__('app.admin.dashboard.operational_kpis_title'))
            ->assertSeeText(__('app.admin.dashboard.operational_kpis_intro'))
            ->assertSeeText($entity->displayName())
            ->assertSee('admin-dashboard-table-scroll', false)
            ->assertSee('dashboard-demo2-shell', false)
            ->assertDontSee('workflow-queue-table', false)
            ->assertDontSeeText(__('app.admin.dashboard.workflow_context_title'))
            ->assertDontSee('href="'.route('admin.users.index').'"', false)
            ->assertDontSee('href="'.route('admin.entities.index').'"', false)
            ->assertDontSee('href="'.route('admin.groups.index').'"', false)
            ->assertDontSee('href="'.route('admin.integrations.index').'"', false)
            ->assertDontSee(route('admin.reports.export'), false);
    }

    /** @return array{Application, ScoutingRequest, User} */
    private function createRequestsWithClarificationReplies(User $admin): array
    {
        $group = Group::query()->where('code', 'organizations')->firstOrFail();

        $entity = Entity::query()->create([
            'group_id' => $group->getKey(),
            'code' => 'counter-studio',
            'name_en' => 'Counter Studio',
            'name_ar' => 'Counter Studio',
            'registration_no' => 'CNT-100',
            'registration_type' => 'company',
            'status' => 'active',
            'email' => 'counter@example.com',
            'phone' => '065555000',
        ]);

        $user = User::query()->create([
            'name' => 'Counter Applicant',
            'username' => 'counter-applicant',
            'email' => 'counter-applicant@example.com',
            'national_id' => '9090909090',
            'phone' => '0799090909',
            'registration_type' => 'company',
            'status' => 'active',
            'password' => Hash::make('Password@123'),
        ]);

        $entity->users()->attach($user->getKey(), [
            'is_primary' => true,
            'status' => 'active',
            'joined_at' => now(),
        ]);
        app(PermissionRegistrar::class)->setPermissionsTeamId($entity->getKey());
        $user->assignRole('applicant_owner');
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);

        $application = Application::query()->create([
            'code' => 'REQ-COUNTER-1',
            'entity_id' => $entity->getKey(),
            'submitted_by_user_id' => $user->getKey(),
            'project_name' => 'Counter Application',
            'project_nationality' => 'jordanian',
            'work_category' => 'documentary',
            'release_method' => 'festival',
            'planned_start_date' => '2026-07-01',
            'planned_end_date' => '2026-07-02',
            'project_summary' => 'Counter application summary.',
            'status' => 'submitted',
            'current_stage' => 'intake',
            'review_note' => 'Need revised file.',
            'reviewed_at' => now()->subHour(),
            'submitted_at' => now()->subHours(2),
        ]);

        $application->statusHistory()->create([
            'user_id' => $admin->getKey(),
            'status' => 'needs_clarification',
            'note' => 'Need revised file.',
            'happened_at' => now()->subHour(),
        ]);

        $application->documents()->create([
            'uploaded_by_user_id' => $user->getKey(),
            'document_type' => 'work_content_summary',
            'title' => 'Counter Revised Form',
            'file_path' => 'application-documents/counter/revised.pdf',
            'original_name' => 'revised.pdf',
            'mime_type' => 'application/pdf',
            'status' => 'submitted',
        ]);

        $scoutingRequest = ScoutingRequest::query()->create([
            'code' => 'SCOUT-COUNTER-1',
            'entity_id' => $entity->getKey(),
            'submitted_by_user_id' => $user->getKey(),
            'project_name' => 'Counter Scout',
            'project_nationality' => 'jordanian',
            'status' => 'submitted',
            'current_stage' => 'intake',
            'review_note' => 'Need updated schedule.',
            'reviewed_at' => now()->subHour(),
            'submitted_at' => now()->subHours(2),
            'metadata' => [
                'producer' => ['producer_name' => 'Counter Producer'],
                'locations' => [],
                'crew' => [],
            ],
        ]);

        $scoutingRequest->statusHistory()->create([
            'user_id' => $admin->getKey(),
            'status' => 'needs_clarification',
            'note' => 'Need updated schedule.',
            'happened_at' => now()->subHour(),
        ]);

        $scoutingRequest->correspondences()->create([
            'created_by_user_id' => $user->getKey(),
            'sender_type' => 'applicant',
            'sender_name' => $entity->displayName(),
            'subject' => 'Updated schedule',
            'message' => 'Sharing the updated scouting schedule.',
        ]);

        return [$application, $scoutingRequest, $user];
    }

    public function test_admin_sidebar_counts_new_requests_and_applicant_replies_once_alongside_inbox_messages(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $summary = route('admin.notifications.summary');
        $empty = ['applications' => 0, 'scouting_requests' => 0, 'contact_center' => 0];
        $this->actingAs($admin)->getJson($summary)->assertOk()->assertJson($empty);
        [$application, $scoutingRequest] = $this->createRequestsWithClarificationReplies($admin);

        $newRequests = collect([$application, $scoutingRequest])->map(function ($request) {
            $new = $request->replicate()->fill([
                'code' => $request->code.'-NEW',
                'review_note' => null,
                'reviewed_at' => null,
                'submitted_at' => now(),
            ]);
            $new->save();

            return $new;
        });

        $admin->notify(new InboxMessageNotification(
            typeKey: 'application_correspondence',
            title: 'Counter inbox message',
            body: 'A fresh applicant message arrived.',
            routeName: 'admin.applications.show',
            routeParameters: ['application' => $application->getKey()],
        ));

        $response = $this->actingAs($admin)->get(route('admin.dashboard'));

        $response
            ->assertOk()
            ->assertSee('data-sidebar-link="applications"', false)
            ->assertSee('data-sidebar-link="scouting_requests"', false)
            ->assertSee('data-sidebar-link="contact_center"', false)
            ->assertSee('data-sidebar-counter="applications">2<', false)
            ->assertSee('data-sidebar-counter="scouting_requests">2<', false)
            ->assertSee('data-sidebar-counter="contact_center">1<', false);

        // Each queue has one new request and one submitted request with an applicant response.
        $this->getJson($summary)->assertOk()->assertJson([
            'applications' => 2, 'scouting_requests' => 2, 'contact_center' => 1, 'unread' => 1,
        ]);
        $newRequests->each->update(['status' => 'under_review']);
        $application->update(['status' => 'under_review']);
        $scoutingRequest->update(['status' => 'under_review']);
        $this->getJson($summary)->assertOk()->assertJson([
            'applications' => 1, 'scouting_requests' => 1, 'contact_center' => 1, 'unread' => 1,
        ]);
        $this->assertNull($admin->notifications()->sole()->read_at);
        $reviewer = User::where('email', 'ref@ref.test')->firstOrFail();
        $this->actingAs($reviewer)->getJson($summary)->assertOk()->assertJson([
            'applications' => 1, 'scouting_requests' => 1, 'contact_center' => 0,
        ]);

        $restricted = User::factory()->create(['status' => 'active', 'registration_type' => 'staff']);
        $rfc = $reviewer->primaryEntity();
        $rfc->users()->attach($restricted, ['is_primary' => true, 'status' => 'active']);
        app(PermissionRegistrar::class)->setPermissionsTeamId($rfc->id);
        $restricted->givePermissionTo('access.admin-panel');
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);
        $this->actingAs($restricted)->getJson($summary)->assertOk()->assertJson($empty);

        $this->actingAs($admin)->postJson(route('notifications.read'), [], ['X-Unread-Count' => '1'])->assertOk();
        $this->getJson($summary)->assertOk()->assertJson([
            'applications' => 1, 'scouting_requests' => 1, 'contact_center' => 0, 'unread' => 0,
        ]);
        $application->update(['status' => 'approved']);
        $scoutingRequest->update(['status' => 'needs_clarification']);
        $this->getJson($summary)->assertOk()->assertJson($empty);

        // Older records can carry a review note without any status history.
        $application->statusHistory()->delete();
        $application->documents()->delete();
        $application->update(['status' => 'under_review', 'submitted_at' => $application->reviewed_at->copy()->addSecond()]);
        $this->getJson($summary)->assertOk()->assertJsonPath('applications', 1);
        $application->update(['review_note' => null]);
        $this->getJson($summary)->assertOk()->assertJson($empty);
    }

    public function test_sidebar_clears_each_reply_on_review_but_not_on_open_and_counts_later_replies(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);
        $this->freezeTime();

        $admin = User::where('email', 'superadmin@rfc.local')->firstOrFail();
        $reviewer = User::where('email', 'ref@ref.test')->firstOrFail();
        [$application, $scouting, $applicant] = $this->createRequestsWithClarificationReplies($admin);
        $summary = route('admin.notifications.summary');
        $both = ['applications' => 1, 'scouting_requests' => 1];
        $none = ['applications' => 0, 'scouting_requests' => 0];

        $this->actingAs($admin)->getJson($summary)->assertOk()->assertJson($both);
        $this->get(route('admin.applications.show', $application))->assertOk();
        $this->get(route('admin.scouting-requests.show', $scouting))->assertOk();
        $this->getJson($summary)->assertOk()->assertJson($both);
        $this->postJson(route('admin.applications.review', $application), ['decision' => 'returned'])
            ->assertUnprocessable();
        $this->postJson(route('admin.scouting-requests.review', $scouting), ['decision' => 'needs_clarification'])
            ->assertUnprocessable();
        $this->getJson($summary)->assertOk()->assertJson($both);

        // A decision saved in the same second as the response still handles it.
        $this->post(route('admin.applications.review', $application), ['decision' => 'accepted'])
            ->assertRedirect(route('admin.applications.show', $application));
        $this->getJson($summary)->assertOk()->assertJson(['applications' => 0, 'scouting_requests' => 1]);
        $this->post(route('admin.scouting-requests.review', $scouting), ['decision' => 'under_review', 'note' => 'Review started'])
            ->assertRedirect(route('admin.scouting-requests.show', $scouting));
        $this->getJson($summary)->assertOk()->assertJson($none);
        $this->actingAs($reviewer)->getJson($summary)->assertOk()->assertJson($none);

        $this->travel(1)->minute();
        $reply = ['subject' => 'Updated dates', 'message' => 'We have confirmed the new dates.'];
        $this->actingAs($applicant)->post(route('applications.correspondence.store', $application), $reply)
            ->assertRedirect(route('applications.show', $application));
        $this->post(route('scouting-requests.correspondence.store', $scouting), $reply)
            ->assertRedirect(route('scouting-requests.show', $scouting));
        $this->actingAs($reviewer)->getJson($summary)->assertOk()->assertJson($both);

        $this->travel(1)->minute();
        $this->actingAs($admin)->post(route('admin.applications.review', $application), ['decision' => 'accepted'])
            ->assertRedirect(route('admin.applications.show', $application));
        $this->post(route('admin.scouting-requests.review', $scouting), ['decision' => 'under_review', 'note' => 'Dates checked'])
            ->assertRedirect(route('admin.scouting-requests.show', $scouting));
        $this->getJson($summary)->assertOk()->assertJson($none);
    }

    public function test_assigned_rfc_reviewer_can_open_application_from_notification_and_submit_review(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $rfcEntity = Entity::query()->where('code', 'rfc-jordan')->firstOrFail();
        $orgGroup = Group::query()->where('code', 'organizations')->firstOrFail();
        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();

        $reviewer = User::query()->create([
            'name' => 'Assigned Reviewer',
            'username' => 'assigned_reviewer',
            'email' => 'assigned-reviewer@example.com',
            'national_id' => '7766554433',
            'phone' => '0791112233',
            'status' => 'active',
            'registration_type' => 'staff',
            'password' => Hash::make('password123'),
        ]);

        $rfcEntity->users()->attach($reviewer->getKey(), [
            'is_primary' => true,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        app(PermissionRegistrar::class)->setPermissionsTeamId($rfcEntity->getKey());
        $reviewer->assignRole('rfc_reviewer');
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);

        $applicantEntity = Entity::query()->create([
            'group_id' => $orgGroup->getKey(),
            'code' => 'reviewer-test-company',
            'name_en' => 'Reviewer Test Company',
            'name_ar' => 'شركة اختبار المراجع',
            'registration_no' => 'REV-100',
            'registration_type' => 'company',
            'status' => 'active',
            'email' => 'reviewer-test@example.com',
            'phone' => '065555100',
        ]);

        $applicant = User::query()->create([
            'name' => 'Applicant User',
            'username' => 'applicant_user',
            'email' => 'applicant-user@example.com',
            'national_id' => '8080808080',
            'phone' => '0798080808',
            'registration_type' => 'company',
            'status' => 'active',
            'password' => Hash::make('Password@123'),
        ]);

        $applicantEntity->users()->attach($applicant->getKey(), [
            'is_primary' => true,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        $application = Application::query()->create([
            'code' => 'REQ-REVIEWER-1',
            'entity_id' => $applicantEntity->getKey(),
            'submitted_by_user_id' => $applicant->getKey(),
            'project_name' => 'Reviewer Notification Flow',
            'project_nationality' => 'jordanian',
            'work_category' => 'feature_film',
            'release_method' => 'cinema',
            'planned_start_date' => '2026-07-01',
            'planned_end_date' => '2026-07-05',
            'project_summary' => 'Test application for reviewer assignment flow.',
            'status' => 'submitted',
            'current_stage' => 'intake',
            'submitted_at' => now()->subDay(),
        ]);

        $this->actingAs($admin)
            ->post(route('admin.applications.assign', $application), [
                'assigned_to_user_id' => $reviewer->getKey(),
            ])
            ->assertRedirect(route('admin.applications.show', $application));

        $reviewer->refresh();
        $notification = $reviewer->notifications()->latest()->first();

        $this->assertNotNull($notification);
        $this->assertSame('application_assignment', data_get($notification->data, 'type_key'));

        $this->withSession(['current_entity_id' => $rfcEntity->getKey()])
            ->actingAs($reviewer)
            ->get(route('notifications.redirect', $notification->getKey()))
            ->assertRedirect(route('admin.applications.show', $application));

        $this->withSession(['current_entity_id' => $rfcEntity->getKey()])
            ->actingAs($reviewer)
            ->get(route('admin.applications.show', $application))
            ->assertOk()
            ->assertSeeText(__('app.admin.applications.review_title'));

        $this->withSession(['current_entity_id' => $rfcEntity->getKey()])
            ->actingAs($reviewer)
            ->post(route('admin.applications.review', $application), [
                'decision' => 'accepted',
                'note' => 'Reviewer accepted the assignment.',
            ])
            ->assertRedirect(route('admin.applications.show', $application));

        $application->refresh();

        $this->assertSame('under_review', $application->status);
        $this->assertSame($reviewer->getKey(), $application->reviewed_by_user_id);
    }

    public function test_user_with_rfc_reviewer_and_rfc_approver_roles_can_see_final_decision_when_request_is_ready(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $rfcEntity = Entity::query()->where('code', 'rfc-jordan')->firstOrFail();
        $orgGroup = Group::query()->where('code', 'organizations')->firstOrFail();

        $user = User::query()->create([
            'name' => 'RFC Combined Reviewer',
            'username' => 'rfc_combined_reviewer',
            'email' => 'rfc-combined@example.com',
            'national_id' => '7711223344',
            'phone' => '0791118899',
            'status' => 'active',
            'registration_type' => 'staff',
            'password' => Hash::make('password123'),
        ]);

        $rfcEntity->users()->attach($user->getKey(), [
            'is_primary' => true,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        app(PermissionRegistrar::class)->setPermissionsTeamId($rfcEntity->getKey());
        $user->assignRole('rfc_reviewer');
        $user->assignRole('rfc_approver');
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);

        $applicantEntity = Entity::query()->create([
            'group_id' => $orgGroup->getKey(),
            'code' => 'combined-role-company',
            'name_en' => 'Combined Role Company',
            'name_ar' => 'شركة الدور المزدوج',
            'registration_no' => 'COMB-100',
            'registration_type' => 'company',
            'status' => 'active',
            'email' => 'combined-role@example.com',
            'phone' => '065550900',
        ]);

        $applicant = User::query()->create([
            'name' => 'Combined Role Applicant',
            'username' => 'combined_role_applicant',
            'email' => 'combined-role-applicant@example.com',
            'national_id' => '7000000001',
            'phone' => '0797000001',
            'registration_type' => 'company',
            'status' => 'active',
            'password' => Hash::make('Password@123'),
        ]);

        $applicantEntity->users()->attach($applicant->getKey(), [
            'is_primary' => true,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        $application = Application::query()->create([
            'code' => 'REQ-COMB-1',
            'entity_id' => $applicantEntity->getKey(),
            'submitted_by_user_id' => $applicant->getKey(),
            'project_name' => 'Combined Role Final Decision',
            'project_nationality' => 'jordanian',
            'work_category' => 'feature_film',
            'release_method' => 'cinema',
            'planned_start_date' => '2026-07-01',
            'planned_end_date' => '2026-07-05',
            'project_summary' => 'Ready for final decision.',
            'status' => 'under_review',
            'current_stage' => 'final_decision',
            'submitted_at' => now()->subDay(),
        ]);

        $application->authorityApprovals()->create([
            'authority_code' => 'public_security',
            'status' => 'approved',
            'reviewed_by_user_id' => $user->getKey(),
            'decided_at' => now(),
        ]);

        $response = $this->withSession(['current_entity_id' => $rfcEntity->getKey()])
            ->actingAs($user)
            ->get(route('admin.applications.show', $application));

        $response
            ->assertOk()
            ->assertSeeText(__('app.admin.applications.review_title'))
            ->assertSeeText(__('app.final_decision.title'))
            ->assertSeeText(__('app.final_decision.submit'));
    }

    public function test_super_admin_can_create_an_authority_user_with_scoped_role(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $entity = Entity::query()->where('code', 'ministry-of-interior')->firstOrFail();
        $organizationGroup = Group::query()->where('code', 'organizations')->firstOrFail();
        $applicantEntity = Entity::query()->create([
            'group_id' => $organizationGroup->getKey(),
            'code' => 'authority-backfill-studio',
            'name_en' => 'Authority Backfill Studio',
            'name_ar' => 'شركة اختبار إشعار الجهة',
            'registration_no' => 'AUTH-BACKFILL-1',
            'registration_type' => 'company',
            'status' => 'active',
            'email' => 'authority-backfill-studio@example.com',
            'phone' => '065559900',
        ]);
        $applicant = User::query()->create([
            'name' => 'Authority Backfill Applicant',
            'username' => 'authority-backfill-applicant',
            'email' => 'authority-backfill-applicant@example.com',
            'national_id' => '1111222200',
            'phone' => '0797777022',
            'status' => 'active',
            'registration_type' => 'company',
            'password' => Hash::make('Password@123'),
        ]);
        $application = Application::query()->create([
            'code' => 'REQ-AUTH-BACKFILL',
            'entity_id' => $applicantEntity->getKey(),
            'submitted_by_user_id' => $applicant->getKey(),
            'project_name' => 'Authority Backfill Request',
            'project_nationality' => 'jordanian',
            'work_category' => 'feature_film',
            'release_method' => 'cinema',
            'planned_start_date' => '2026-09-01',
            'planned_end_date' => '2026-09-03',
            'project_summary' => 'Open approval should be sent to newly added authority users.',
            'status' => 'submitted',
            'current_stage' => 'authority_approvals',
            'submitted_at' => now()->subHour(),
        ]);
        $approval = ApplicationAuthorityApproval::query()->create([
            'application_id' => $application->getKey(),
            'authority_code' => 'airports',
            'entity_id' => $entity->getKey(),
            'status' => 'pending',
        ]);

        $response = $this->actingAs($admin)->post(route('admin.users.store'), [
            'name' => 'Authority Manager',
            'username' => 'authority_manager',
            'email' => 'authority.manager@example.com',
            'national_id' => '1111222233',
            'phone' => '0797777000',
            'password' => 'Authority@123',
            'password_confirmation' => 'Authority@123',
            'entity_id' => $entity->getKey(),
            'roles' => ['authority_approver'],
            'job_title' => 'Director',
            'is_primary' => 1,
        ]);

        $response->assertRedirect(route('admin.users.index'));

        $user = User::query()->where('email', 'authority.manager@example.com')->firstOrFail();

        $this->assertSame('staff', $user->registration_type);
        $this->assertDatabaseHas('entity_user', [
            'entity_id' => $entity->getKey(),
            'user_id' => $user->getKey(),
            'job_title' => 'Director',
            'is_primary' => 1,
        ]);

        app(PermissionRegistrar::class)->setPermissionsTeamId($entity->getKey());
        $this->assertTrue($user->hasRole('authority_approver'));
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);

        $this->assertTrue($user->fresh()->unreadNotifications->contains(
            fn ($notification): bool => data_get($notification->data, 'type_key') === 'authority_approval_requested'
                && (int) data_get($notification->data, 'authority_approval_id') === $approval->getKey()
        ));
    }

    public function test_create_user_form_displays_server_validation_errors(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();

        $response = $this->actingAs($admin)
            ->from(route('admin.users.create'))
            ->post(route('admin.users.store'), [
                'name' => 'Incomplete Security Test User',
                'job_title' => 'Security Tester',
            ]);

        $response
            ->assertRedirect(route('admin.users.create'))
            ->assertSessionHasErrors([
                'username',
                'email',
                'national_id',
                'phone',
                'password',
                'entity_id',
                'roles',
            ]);

        $page = $this->get(route('admin.users.create'));

        $page
            ->assertOk()
            ->assertSee('data-user-create-validation-summary', false)
            ->assertSeeText('Review the highlighted fields and correct the errors before creating the user.')
            ->assertSeeText('The national ID field is required.')
            ->assertSee('id="national_id"', false)
            ->assertSee('is-invalid', false);
    }

    public function test_super_admin_can_create_user_with_multiple_scoped_roles(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $entity = Entity::query()->where('code', 'ministry-of-interior')->firstOrFail();

        $response = $this->actingAs($admin)->post(route('admin.users.store'), [
            'name' => 'Authority Team Lead',
            'username' => 'authority_team_lead',
            'email' => 'authority.teamlead@example.com',
            'national_id' => '1111222244',
            'phone' => '0797777011',
            'password' => 'Authority@123',
            'password_confirmation' => 'Authority@123',
            'entity_id' => $entity->getKey(),
            'roles' => ['authority_reviewer', 'authority_approver'],
            'job_title' => 'Team Lead',
            'is_primary' => 1,
        ]);

        $response->assertRedirect(route('admin.users.index'));

        $user = User::query()->where('email', 'authority.teamlead@example.com')->firstOrFail();

        app(PermissionRegistrar::class)->setPermissionsTeamId($entity->getKey());
        $this->assertTrue($user->hasRole('authority_reviewer'));
        $this->assertTrue($user->hasRole('authority_approver'));
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);

        $this->assertDatabaseHas('user_role_assignment_audits', [
            'user_id' => $user->getKey(),
            'entity_id' => $entity->getKey(),
            'role_name' => 'authority_reviewer',
            'action' => 'added',
            'changed_by_user_id' => $admin->getKey(),
        ]);

        $this->assertDatabaseHas('user_role_assignment_audits', [
            'user_id' => $user->getKey(),
            'entity_id' => $entity->getKey(),
            'role_name' => 'authority_approver',
            'action' => 'added',
            'changed_by_user_id' => $admin->getKey(),
        ]);
    }

    public function test_super_admin_can_add_multiple_roles_to_user_membership(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $entity = Entity::query()->where('code', 'rfc-jordan')->firstOrFail();
        $user = User::query()->create([
            'name' => 'RFC Dual Role User',
            'username' => 'rfc-dual-role-user',
            'email' => 'rfc-dual-role-user@example.com',
            'national_id' => '5555666677',
            'phone' => '0797333222',
            'status' => 'active',
            'registration_type' => 'staff',
            'password' => Hash::make('Password@123'),
        ]);

        $response = $this->actingAs($admin)->post(route('admin.users.memberships.store', $user->getKey()), [
            'entity_id' => $entity->getKey(),
            'roles' => ['rfc_reviewer', 'rfc_approver'],
            'job_title' => 'Committee Member',
            'is_primary' => 1,
        ]);

        $response->assertRedirect(route('admin.users.show', $user->getKey()));

        app(PermissionRegistrar::class)->setPermissionsTeamId($entity->getKey());
        $this->assertTrue($user->fresh()->hasRole('rfc_reviewer'));
        $this->assertTrue($user->fresh()->hasRole('rfc_approver'));
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);

        $this->assertDatabaseHas('entity_user', [
            'entity_id' => $entity->getKey(),
            'user_id' => $user->getKey(),
            'job_title' => 'Committee Member',
            'is_primary' => 1,
        ]);
    }

    public function test_seeded_super_admin_can_open_producers_directory(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $group = Group::query()->where('code', 'organizations')->firstOrFail();

        $companyEntity = Entity::query()->create([
            'group_id' => $group->getKey(),
            'name_en' => 'Creative Production House',
            'name_ar' => 'Creative Production House',
            'registration_no' => 'COM-200',
            'registration_type' => 'company',
            'status' => 'active',
        ]);

        $studentEntity = Entity::query()->create([
            'group_id' => $group->getKey(),
            'name_en' => 'Film Student',
            'name_ar' => 'Film Student',
            'registration_no' => 'STU-300',
            'national_id' => '2000000002',
            'registration_type' => 'student',
            'status' => 'active',
        ]);

        $companyUser = User::query()->create([
            'name' => 'Company Owner',
            'username' => 'company-owner',
            'email' => 'company-owner@example.com',
            'national_id' => '2000000001',
            'phone' => '0792000001',
            'registration_type' => 'company',
            'status' => 'active',
            'password' => Hash::make('Password@123'),
        ]);

        $studentUser = User::query()->create([
            'name' => 'Student Producer',
            'username' => 'student-producer',
            'email' => 'student-producer@example.com',
            'national_id' => '2000000002',
            'phone' => '0792000002',
            'registration_type' => 'student',
            'status' => 'active',
            'password' => Hash::make('Password@123'),
        ]);

        $companyEntity->forceFill([
            'status' => 'pending_review',
            'email' => 'company-owner@example.com',
            'phone' => '0792000001',
            'metadata' => [
                'address' => 'Amman',
                'description' => 'Production company',
                'review' => [
                    'note' => 'Pending review',
                ],
            ],
        ])->save();
        $companyEntity->users()->attach($companyUser->getKey(), [
            'is_primary' => true,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        $studentEntity->forceFill([
            'email' => 'student-producer@example.com',
            'phone' => '0792000002',
        ])->save();
        $studentEntity->users()->attach($studentUser->getKey(), [
            'is_primary' => true,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        $response = $this->actingAs($admin)->get(route('admin.producers.index'));

        $response
            ->assertOk()
            ->assertSeeText('Producers')
            ->assertSee('admin-producers-table-scroll', false)
            ->assertSee('admin-producers-table', false)
            ->assertSeeText('Creative Production House')
            ->assertSeeText('Film Student')
            ->assertSeeText('Company Owner')
            ->assertSeeText('Student Producer')
            ->assertSeeText(__('app.registration_types.company'))
            ->assertSeeText(__('app.registration_types.student'));
    }

    public function test_super_admin_can_open_entity_create_page(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();

        $response = $this->actingAs($admin)->get(route('admin.entities.create'));

        $response
            ->assertOk()
            ->assertSeeText('Create New Entity')
            ->assertSeeText('Create entity');
    }

    public function test_super_admin_can_filter_entities_index(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $group = Group::query()->where('code', 'organizations')->firstOrFail();

        $match = Entity::query()->create([
            'group_id' => $group->getKey(),
            'name_en' => 'Filter Match Entity',
            'name_ar' => 'Filter Match Entity',
            'registration_no' => 'FILTER-100',
            'status' => 'pending_review',
            'registration_type' => 'company',
        ]);

        Entity::query()->create([
            'group_id' => $group->getKey(),
            'name_en' => 'Other Entity',
            'name_ar' => 'Other Entity',
            'registration_no' => 'OTHER-200',
            'status' => 'active',
            'registration_type' => 'company',
        ]);

        $response = $this->actingAs($admin)->get(route('admin.entities.index', [
            'q' => 'FILTER-100',
            'status' => 'pending_review',
        ]));

        $response
            ->assertOk()
            ->assertSee('admin-entities-index-layout', false)
            ->assertSee('admin-entities-directory-table-scroll', false)
            ->assertSee('admin-entities-directory-table', false)
            ->assertSee('entity-directory-action" href="'.route('admin.entities.show', $match).'#registration-review"', false)
            ->assertSeeText('Filter Match Entity')
            ->assertDontSeeText('Other Entity');
    }

    public function test_super_admin_can_see_authority_entities_in_entities_directory(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();

        $response = $this->actingAs($admin)->get(route('admin.entities.index'));

        $response
            ->assertOk()
            ->assertSee('admin-entities-internal-table-scroll', false)
            ->assertSee('admin-entities-internal-table', false)
            ->assertSee('<col style="width: 130px">', false)
            ->assertSeeText('Official and Internal Entities')
            ->assertSeeText('Authorities')
            ->assertSeeText('Public Security Directorate');
    }

    public function test_authority_entity_profile_shows_routing_and_workload_context(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $authorityEntity = Entity::query()->where('code', 'greater-amman-municipality')->firstOrFail();
        $organizationGroup = Group::query()->where('code', 'organizations')->firstOrFail();

        $applicant = User::query()->create([
            'name' => 'Authority Profile Applicant',
            'username' => 'authority_profile_applicant',
            'email' => 'authority-profile-applicant@example.com',
            'phone' => '0793666000',
            'registration_type' => 'company',
            'status' => 'active',
            'password' => Hash::make('Password@123'),
        ]);

        $applicantEntity = Entity::query()->create([
            'group_id' => $organizationGroup->getKey(),
            'name_en' => 'Authority Profile Company',
            'name_ar' => 'شركة ملف الجهة',
            'registration_no' => 'AUTH-PROFILE-100',
            'registration_type' => 'company',
            'status' => 'active',
            'email' => 'authority-profile-company@example.com',
            'phone' => '065551212',
        ]);

        $applicantEntity->users()->attach($applicant->getKey(), [
            'is_primary' => true,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        $application = Application::query()->create([
            'code' => 'REQ-AUTH-100',
            'entity_id' => $applicantEntity->getKey(),
            'submitted_by_user_id' => $applicant->getKey(),
            'project_name' => 'Authority Routed Project',
            'project_nationality' => 'jordanian',
            'work_category' => 'feature_film',
            'release_method' => 'cinema',
            'planned_start_date' => '2026-07-01',
            'planned_end_date' => '2026-07-10',
            'project_summary' => 'A project routed to an authority profile.',
            'status' => 'under_review',
            'current_stage' => 'authority_review',
            'submitted_at' => now()->subDays(2),
        ]);

        $rule = ApprovalRoutingRule::query()->create([
            'name' => 'Municipal Routing Rule',
            'request_type' => 'application',
            'approval_code' => 'municipalities',
            'target_entity_id' => $authorityEntity->getKey(),
            'conditions' => [],
            'priority' => 10,
            'is_active' => true,
        ]);

        ApplicationAuthorityApproval::query()->create([
            'application_id' => $application->getKey(),
            'authority_code' => 'municipalities',
            'entity_id' => $authorityEntity->getKey(),
            'approval_routing_rule_id' => $rule->getKey(),
            'status' => 'in_review',
        ]);

        $response = $this->actingAs($admin)->get(route('admin.entities.show', $authorityEntity));

        $response
            ->assertOk()
            ->assertSee('admin-entity-authority-routing-table', false)
            ->assertSee('admin-entity-authority-workload-table', false)
            ->assertSeeText('Authority Operations')
            ->assertSeeText('Municipal Routing Rule')
            ->assertSeeText('Authority Request Workload')
            ->assertSeeText('Authority Routed Project');
    }

    public function test_super_admin_can_create_default_routing_rule_from_authority_entity_profile(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $authorityEntity = Entity::query()->where('code', 'greater-amman-municipality')->firstOrFail();

        $response = $this->actingAs($admin)->post(route('admin.entities.authority-routing.store', $authorityEntity), [
            'name' => 'Direct Authority Rule',
            'approval_code' => 'drones',
            'priority' => 25,
            'is_active' => 1,
        ]);

        $response->assertRedirect(route('admin.entities.show', $authorityEntity));

        $this->assertDatabaseHas('approval_routing_rules', [
            'name' => 'Direct Authority Rule',
            'request_type' => 'application',
            'approval_code' => 'drones',
            'target_entity_id' => $authorityEntity->getKey(),
            'priority' => 25,
            'is_active' => true,
        ]);
    }

    public function test_super_admin_can_manage_member_roles_from_entity_profile(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $authorityEntity = Entity::query()->where('code', 'greater-amman-municipality')->firstOrFail();

        $member = User::query()->create([
            'name' => 'Entity Role Member',
            'username' => 'entity_role_member',
            'email' => 'entity-role-member@example.com',
            'phone' => '0793888000',
            'status' => 'active',
            'password' => Hash::make('Password@123'),
        ]);

        $storeResponse = $this->actingAs($admin)->post(route('admin.entities.members.store', $authorityEntity), [
            'user_id' => $member->getKey(),
            'roles' => ['authority_reviewer', 'authority_approver'],
            'job_title' => 'Authority Member',
            'is_primary' => 1,
        ]);

        $storeResponse->assertRedirect(route('admin.entities.show', $authorityEntity));

        $this->assertTrue($member->fresh()->roleNamesForEntity($authorityEntity)->contains('authority_reviewer'));
        $this->assertTrue($member->fresh()->roleNamesForEntity($authorityEntity)->contains('authority_approver'));

        $deleteResponse = $this->actingAs($admin)->post(route('admin.entities.members.roles.delete', [
            'entity' => $authorityEntity->getKey(),
            'user' => $member->getKey(),
            'role' => 'authority_reviewer',
        ]));

        $deleteResponse->assertRedirect(route('admin.entities.show', $authorityEntity));

        $this->assertFalse($member->fresh()->roleNamesForEntity($authorityEntity)->contains('authority_reviewer'));
        $this->assertTrue($member->fresh()->roleNamesForEntity($authorityEntity)->contains('authority_approver'));
    }

    public function test_super_admin_can_manage_member_lifecycle_from_entity_profile(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $authorityEntity = Entity::query()->where('code', 'greater-amman-municipality')->firstOrFail();

        $firstMember = User::query()->create([
            'name' => 'Entity Lifecycle Member One',
            'username' => 'entity_lifecycle_member_one',
            'email' => 'entity-lifecycle-member-one@example.com',
            'phone' => '0793888111',
            'status' => 'active',
            'password' => Hash::make('Password@123'),
        ]);

        $secondMember = User::query()->create([
            'name' => 'Entity Lifecycle Member Two',
            'username' => 'entity_lifecycle_member_two',
            'email' => 'entity-lifecycle-member-two@example.com',
            'phone' => '0793888222',
            'status' => 'active',
            'password' => Hash::make('Password@123'),
        ]);

        $this->actingAs($admin)->post(route('admin.entities.members.store', $authorityEntity), [
            'user_id' => $firstMember->getKey(),
            'roles' => ['authority_reviewer'],
            'job_title' => 'First Member',
            'is_primary' => 1,
        ]);

        $this->actingAs($admin)->post(route('admin.entities.members.store', $authorityEntity), [
            'user_id' => $secondMember->getKey(),
            'roles' => ['authority_approver'],
            'job_title' => 'Second Member',
            'is_primary' => 0,
        ]);

        $primaryResponse = $this->actingAs($admin)->post(route('admin.entities.members.primary', [
            'entity' => $authorityEntity->getKey(),
            'user' => $secondMember->getKey(),
        ]));

        $primaryResponse->assertRedirect(route('admin.entities.show', $authorityEntity));

        $this->assertDatabaseHas('entity_user', [
            'entity_id' => $authorityEntity->getKey(),
            'user_id' => $secondMember->getKey(),
            'is_primary' => true,
        ]);
        $this->assertDatabaseHas('entity_user', [
            'entity_id' => $authorityEntity->getKey(),
            'user_id' => $firstMember->getKey(),
            'is_primary' => false,
        ]);

        $statusResponse = $this->actingAs($admin)->post(route('admin.entities.members.status', [
            'entity' => $authorityEntity->getKey(),
            'user' => $firstMember->getKey(),
        ]), [
            'status' => 'inactive',
        ]);

        $statusResponse->assertRedirect(route('admin.entities.show', $authorityEntity));

        $this->assertDatabaseHas('entity_user', [
            'entity_id' => $authorityEntity->getKey(),
            'user_id' => $firstMember->getKey(),
            'status' => 'inactive',
        ]);

        $deleteResponse = $this->actingAs($admin)->post(route('admin.entities.members.delete', [
            'entity' => $authorityEntity->getKey(),
            'user' => $secondMember->getKey(),
        ]));

        $deleteResponse->assertRedirect(route('admin.entities.show', $authorityEntity));

        $this->assertDatabaseMissing('entity_user', [
            'entity_id' => $authorityEntity->getKey(),
            'user_id' => $secondMember->getKey(),
        ]);
        $this->assertFalse($secondMember->fresh()->roleNamesForEntity($authorityEntity)->contains('authority_approver'));
    }

    public function test_super_admin_can_manage_authority_default_delegation_from_entity_profile(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $authorityEntity = Entity::query()->where('code', 'greater-amman-municipality')->firstOrFail();

        $delegate = User::query()->create([
            'name' => 'Authority Delegate',
            'username' => 'authority_delegate',
            'email' => 'authority-delegate@example.com',
            'phone' => '0793888333',
            'status' => 'active',
            'password' => Hash::make('Password@123'),
        ]);

        $this->actingAs($admin)->post(route('admin.entities.members.store', $authorityEntity), [
            'user_id' => $delegate->getKey(),
            'roles' => ['authority_approver'],
            'job_title' => 'Delegate',
            'is_primary' => 0,
        ]);

        $response = $this->actingAs($admin)->post(route('admin.entities.authority-delegation.update', $authorityEntity), [
            'approval_code' => 'municipalities',
            'assigned_user_id' => $delegate->getKey(),
        ]);

        $response->assertRedirect(route('admin.entities.show', $authorityEntity));

        $this->assertSame(
            $delegate->getKey(),
            $authorityEntity->fresh()->authorityDelegatedUserIdFor('municipalities'),
        );

        $showResponse = $this->actingAs($admin)->get(route('admin.entities.show', $authorityEntity));

        $showResponse
            ->assertOk()
            ->assertSee('admin-entity-authority-delegation-table', false)
            ->assertSeeText('Authority Inbox Delegation')
            ->assertSeeText('Authority Delegate');
    }

    public function test_super_admin_can_manage_authority_response_times_from_dedicated_page(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $authorityEntity = Entity::query()->where('code', 'greater-amman-municipality')->firstOrFail();
        $rfcEntity = Entity::query()->where('code', 'rfc-jordan')->firstOrFail();

        $rfcAdmin = User::query()->create([
            'name' => 'RFC SLA Admin',
            'username' => 'rfc_sla_admin',
            'email' => 'rfc-sla-admin@example.com',
            'phone' => '0793222333',
            'status' => 'active',
            'password' => Hash::make('Password@123'),
        ]);

        $rfcAdmin->entities()->attach($rfcEntity->getKey(), [
            'is_primary' => true,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        app(PermissionRegistrar::class)->setPermissionsTeamId($rfcEntity->getKey());
        $rfcAdmin->assignRole('rfc_admin');
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);

        $response = $this->actingAs($admin)->post(route('admin.authority-escalations.update', $authorityEntity), [
            'response_time_days' => '٢',
            'escalation_user_ids' => [$admin->getKey()],
            'escalation_role_names' => ['rfc_admin'],
        ]);

        $response->assertRedirect(route('admin.authority-escalations.index'));

        $settings = $authorityEntity->fresh()->authoritySlaSettings();

        $this->assertSame(2, $settings['response_time_days']);
        $this->assertSame([$admin->getKey()], $settings['escalation_user_ids']);
        $this->assertSame(['rfc_admin'], $settings['escalation_role_names']);

        $pageResponse = $this->actingAs($admin)->get(route('admin.authority-escalations.index'));

        $pageResponse
            ->assertOk()
            ->assertSeeText('Authority Response Time Control')
            ->assertSeeText('Greater Amman Municipality')
            ->assertSee('inputmode="numeric"', false)
            ->assertSeeText('RFC Admin');
    }

    public function test_super_admin_can_open_and_export_authority_escalation_report(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $authorityEntity = Entity::query()->where('code', 'greater-amman-municipality')->firstOrFail();
        $organizationGroup = Group::query()->where('code', 'organizations')->firstOrFail();
        $authorityHandler = User::query()->create([
            'name' => 'Authority Drilldown Owner',
            'username' => 'authority_drilldown_owner',
            'email' => 'authority-drilldown-owner@example.com',
            'national_id' => '8080808080',
            'phone' => '0795552200',
            'status' => 'active',
            'password' => Hash::make('Password@123'),
        ]);
        $replacementHandler = User::query()->create([
            'name' => 'Authority Replacement Owner',
            'username' => 'authority_replacement_owner',
            'email' => 'authority-replacement-owner@example.com',
            'national_id' => '8080808081',
            'phone' => '0795552201',
            'status' => 'active',
            'password' => Hash::make('Password@123'),
        ]);

        $authorityEntity->users()->attach($authorityHandler->getKey(), [
            'is_primary' => true,
            'status' => 'active',
            'joined_at' => now(),
        ]);
        $authorityEntity->users()->attach($replacementHandler->getKey(), [
            'is_primary' => false,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        app(PermissionRegistrar::class)->setPermissionsTeamId($authorityEntity->getKey());
        $authorityHandler->assignRole('authority_approver');
        $replacementHandler->assignRole('authority_approver');
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);

        $authorityEntity->forceFill([
            'metadata' => [
                ...($authorityEntity->metadata ?? []),
                'authority_sla' => [
                    'response_time_days' => 2,
                    'escalation_user_ids' => [$admin->getKey()],
                    'escalation_role_names' => [],
                ],
            ],
        ])->save();

        $applicantEntity = Entity::query()->create([
            'group_id' => $organizationGroup->getKey(),
            'code' => 'sla-report-org',
            'name_en' => 'SLA Report Studio',
            'name_ar' => 'شركة تقرير الاستجابة',
            'registration_no' => 'SLA-200',
            'registration_type' => 'company',
            'status' => 'active',
            'email' => 'sla-report-studio@example.com',
            'phone' => '065551200',
        ]);

        $applicant = User::query()->create([
            'name' => 'SLA Report Applicant',
            'username' => 'sla_report_applicant',
            'email' => 'sla-report-applicant@example.com',
            'national_id' => '9090909090',
            'phone' => '0795551200',
            'registration_type' => 'company',
            'status' => 'active',
            'password' => Hash::make('Password@123'),
        ]);

        $application = Application::query()->create([
            'code' => 'REQ-SLA-200',
            'entity_id' => $applicantEntity->getKey(),
            'submitted_by_user_id' => $applicant->getKey(),
            'project_name' => 'Escalation Report Project',
            'project_nationality' => 'jordanian',
            'work_category' => 'feature_film',
            'release_method' => 'cinema',
            'planned_start_date' => '2026-11-01',
            'planned_end_date' => '2026-11-14',
            'estimated_crew_count' => 20,
            'estimated_budget' => 45000,
            'project_summary' => 'Used to verify the authority SLA report.',
            'status' => 'submitted',
            'current_stage' => 'authority_approvals',
            'submitted_at' => now()->subDays(5),
        ]);

        $approval = $application->authorityApprovals()->create([
            'authority_code' => 'municipality',
            'entity_id' => $authorityEntity->getKey(),
            'assigned_user_id' => $authorityHandler->getKey(),
            'assigned_at' => now()->subDays(2),
            'status' => 'in_review',
            'escalated_at' => now()->subDay(),
        ]);

        $approval->forceFill([
            'created_at' => now()->subDays(4),
            'updated_at' => now()->subDay(),
        ])->saveQuietly();

        $application->statusHistory()->create([
            'user_id' => null,
            'status' => $application->status,
            'note' => __('app.workflow.history.authority_escalated', [
                'authority' => $approval->localizedAuthority(),
            ]),
            'metadata' => [
                'type' => 'authority_escalated',
                'approval_id' => $approval->getKey(),
                'authority_code' => $approval->authority_code,
            ],
            'happened_at' => now()->subDay(),
        ]);

        $response = $this->actingAs($admin)->get(route('admin.authority-escalations.report', [
            'window' => '30',
            'authority' => $authorityEntity->getKey(),
        ]));

        $response
            ->assertOk()
            ->assertSeeText('Authority SLA Bottleneck Report')
            ->assertSeeText('Greater Amman Municipality')
            ->assertSeeText('Most delayed live approvals')
            ->assertSeeText('Escalation Report Project')
            ->assertSeeText('Open request')
            ->assertSeeText('Greater Amman Municipality queue and escalation trail')
            ->assertSeeText('Live authority queue')
            ->assertSeeText('Recent escalation activity')
            ->assertSeeText('Back to all authorities')
            ->assertSeeText('Open owner')
            ->assertSeeText('Open authority')
            ->assertSeeText('Bulk reassignment')
            ->assertSeeText('Quick reassignment')
            ->assertSee('action="'.route('admin.applications.approvals.assign', [$application, $approval]).'"', false)
            ->assertSee('action="'.route('admin.authority-escalations.bulk-assign', $authorityEntity).'"', false)
            ->assertSee('href="'.route('admin.users.show', $authorityHandler).'"', false)
            ->assertSee('href="'.route('admin.entities.show', $authorityEntity).'"', false);

        $bulkAssignResponse = $this->actingAs($admin)->post(route('admin.authority-escalations.bulk-assign', $authorityEntity), [
            'window' => '30',
            'approval_ids' => [$approval->getKey()],
            'assigned_user_id' => $replacementHandler->getKey(),
            'assignment_note' => 'Shift this overdue item to the backup approver.',
        ]);

        $bulkAssignResponse->assertRedirect(route('admin.authority-escalations.report', [
            'window' => '30',
            'authority' => $authorityEntity->getKey(),
        ]));

        $this->assertDatabaseHas('application_authority_approvals', [
            'id' => $approval->getKey(),
            'assigned_user_id' => $replacementHandler->getKey(),
        ]);

        $exportResponse = $this->actingAs($admin)->get(route('admin.authority-escalations.export', [
            'window' => '30',
            'authority' => $authorityEntity->getKey(),
        ]));

        $exportResponse->assertOk();
        $content = $exportResponse->streamedContent();

        $this->assertStringContainsString('Greater Amman Municipality', $content);
        $this->assertStringContainsString('Municipalities', $content);
    }

    public function test_super_admin_can_filter_users_index(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();

        User::query()->create([
            'name' => 'Pending NGO User',
            'username' => 'pending-ngo-user',
            'email' => 'pending-ngo@example.com',
            'phone' => '0797111000',
            'status' => 'pending_review',
            'registration_type' => 'ngo',
            'password' => Hash::make('password123'),
        ]);

        User::query()->create([
            'name' => 'Active Student User',
            'username' => 'active-student-user',
            'email' => 'active-student@example.com',
            'national_id' => '3003003003',
            'phone' => '0797222000',
            'status' => 'active',
            'registration_type' => 'student',
            'password' => Hash::make('password123'),
        ]);

        $response = $this->actingAs($admin)->get(route('admin.users.index', [
            'status' => 'pending_review',
            'registration_type' => 'ngo',
        ]));

        $response
            ->assertOk()
            ->assertSee('admin-users-index-layout', false)
            ->assertSee('admin-users-directory-table-scroll', false)
            ->assertSee('admin-users-directory-table', false)
            ->assertSee('<col style="width: 270px">', false)
            ->assertSeeText('Pending NGO User')
            ->assertDontSeeText('Active Student User');
    }

    public function test_super_admin_can_remove_a_role_from_existing_user_membership(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $rfcEntity = Entity::query()->where('code', 'rfc-jordan')->firstOrFail();

        $user = User::query()->create([
            'name' => 'Role Removal User',
            'username' => 'role-removal-user',
            'email' => 'role-removal-user@example.com',
            'national_id' => '4999555566',
            'phone' => '0797444000',
            'status' => 'active',
            'registration_type' => 'staff',
            'password' => Hash::make('password123'),
        ]);

        $user->entities()->attach($rfcEntity->getKey(), [
            'is_primary' => true,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        app(PermissionRegistrar::class)->setPermissionsTeamId($rfcEntity->getKey());
        $user->assignRole('rfc_reviewer');
        $user->assignRole('rfc_approver');
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);

        $response = $this->actingAs($admin)->post(route('admin.users.memberships.roles.delete', [
            'user' => $user->getKey(),
            'entity' => $rfcEntity->getKey(),
            'role' => 'rfc_reviewer',
        ]));

        $response->assertRedirect(route('admin.users.show', $user->getKey()));

        app(PermissionRegistrar::class)->setPermissionsTeamId($rfcEntity->getKey());
        $this->assertFalse($user->fresh()->hasRole('rfc_reviewer'));
        $this->assertTrue($user->fresh()->hasRole('rfc_approver'));
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);

        $this->assertDatabaseHas('user_role_assignment_audits', [
            'user_id' => $user->getKey(),
            'entity_id' => $rfcEntity->getKey(),
            'role_name' => 'rfc_reviewer',
            'action' => 'removed',
            'changed_by_user_id' => $admin->getKey(),
        ]);

        $showResponse = $this->actingAs($admin)->get(route('admin.users.show', $user->getKey()));

        $showResponse
            ->assertOk()
            ->assertSee('admin-user-memberships-table', false)
            ->assertSee('admin-user-role-history-table', false)
            ->assertSeeText('Role Change History')
            ->assertSeeText(__('app.roles.rfc_reviewer'))
            ->assertSeeText('Removed');
    }

    public function test_users_index_displays_internal_users_without_explicit_registration_type_in_staff_tab(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $rfcEntity = Entity::query()->where('code', 'rfc-jordan')->firstOrFail();

        $user = User::query()->create([
            'name' => 'RFC Reviewer Hidden',
            'username' => 'rfc-reviewer-hidden',
            'email' => 'rfc-reviewer-hidden@example.com',
            'national_id' => '4444555566',
            'phone' => '0797333000',
            'status' => 'active',
            'password' => Hash::make('password123'),
        ]);

        $user->entities()->attach($rfcEntity->getKey(), [
            'job_title' => 'Reviewer',
            'is_primary' => true,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        $response = $this->actingAs($admin)->get(route('admin.users.index'));

        $response
            ->assertOk()
            ->assertSeeText('RFC Reviewer Hidden')
            ->assertSeeText(__('app.registration_types.staff'));
    }

    public function test_rfc_approver_sees_unresolved_authority_approvals_when_final_decision_is_blocked(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $rfcEntity = Entity::query()->where('code', 'rfc-jordan')->firstOrFail();
        $targetAuthority = Entity::query()->where('code', 'greater-amman-municipality')->firstOrFail();
        $orgGroup = Group::query()->where('code', 'organizations')->firstOrFail();

        $approver = User::query()->create([
            'name' => 'RFC Approver Only',
            'username' => 'rfc_approver_only',
            'email' => 'rfc-approver-only@example.com',
            'national_id' => '7111222233',
            'phone' => '0797444999',
            'status' => 'active',
            'registration_type' => 'staff',
            'password' => Hash::make('password123'),
        ]);

        $rfcEntity->users()->attach($approver->getKey(), [
            'is_primary' => true,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        app(PermissionRegistrar::class)->setPermissionsTeamId($rfcEntity->getKey());
        $approver->assignRole('rfc_approver');
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);

        $applicantEntity = Entity::query()->create([
            'group_id' => $orgGroup->getKey(),
            'code' => 'blocked-decision-company',
            'name_en' => 'Blocked Decision Company',
            'name_ar' => 'شركة القرار المعلق',
            'registration_no' => 'BLK-100',
            'registration_type' => 'company',
            'status' => 'active',
            'email' => 'blocked-decision@example.com',
            'phone' => '065550901',
        ]);

        $applicant = User::query()->create([
            'name' => 'Blocked Decision Applicant',
            'username' => 'blocked_decision_applicant',
            'email' => 'blocked-decision-applicant@example.com',
            'national_id' => '7000000002',
            'phone' => '0797000002',
            'registration_type' => 'company',
            'status' => 'active',
            'password' => Hash::make('Password@123'),
        ]);

        $applicantEntity->users()->attach($applicant->getKey(), [
            'is_primary' => true,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        $application = Application::query()->create([
            'code' => 'REQ-BLOCK-1',
            'entity_id' => $applicantEntity->getKey(),
            'submitted_by_user_id' => $applicant->getKey(),
            'project_name' => 'Blocked Final Decision',
            'project_nationality' => 'jordanian',
            'work_category' => 'feature_film',
            'release_method' => 'cinema',
            'planned_start_date' => '2026-08-01',
            'planned_end_date' => '2026-08-05',
            'project_summary' => 'Still waiting on authority.',
            'status' => 'under_review',
            'current_stage' => 'authority_review',
            'submitted_at' => now()->subDay(),
        ]);

        ApplicationAuthorityApproval::query()->create([
            'application_id' => $application->getKey(),
            'authority_code' => 'municipalities',
            'entity_id' => $targetAuthority->getKey(),
            'status' => 'pending',
            'note' => 'Waiting for authority review.',
        ]);

        $response = $this->withSession(['current_entity_id' => $rfcEntity->getKey()])
            ->actingAs($approver)
            ->get(route('admin.applications.show', $application));

        $response
            ->assertOk()
            ->assertSeeText(__('app.final_decision.approver_waiting_hint'))
            ->assertSeeText(__('app.final_decision.pending_approvals_detail_title'))
            ->assertSeeText($targetAuthority->displayName())
            ->assertSeeText(__('app.approvals.statuses.pending'));
    }

    public function test_super_admin_can_filter_groups_index(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();

        $response = $this->actingAs($admin)->get(route('admin.groups.index', [
            'role' => 'authority_approver',
        ]));

        $response
            ->assertOk()
            ->assertSeeText('Authorities')
            ->assertDontSeeText('Individuals');
    }

    public function test_super_admin_can_update_role_permissions_from_groups_page(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();

        $response = $this->actingAs($admin)->post(route('admin.groups.roles.permissions.update', 'rfc_reviewer'), [
            'permissions' => [
                'access.admin-panel',
                'applications.view.all',
                'reports.view.all',
                'reports.export',
            ],
        ]);

        $response->assertRedirect(route('admin.groups.index'));
        $response->assertSessionHas('status');

        $role = Role::query()->where('name', 'rfc_reviewer')->firstOrFail();
        $expectedPermissions = [
            'access.admin-panel',
            'applications.view.all',
            'reports.view.all',
            'reports.export',
        ];
        $actualPermissions = $role->permissions()->pluck('name')->all();

        sort($expectedPermissions);
        sort($actualPermissions);

        $this->assertSame($expectedPermissions, $actualPermissions);
    }

    public function test_super_admin_permissions_are_locked_from_groups_page(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();

        $response = $this->actingAs($admin)->from(route('admin.groups.index'))->post(route('admin.groups.roles.permissions.update', 'super_admin'), [
            'permissions' => [
                'reports.view.all',
            ],
        ]);

        $response
            ->assertRedirect(route('admin.groups.index'))
            ->assertSessionHasErrors('role');

        $role = Role::query()->where('name', 'super_admin')->firstOrFail();

        $this->assertTrue($role->hasPermissionTo('permissions.manage'));
        $this->assertTrue($role->hasPermissionTo('users.manage'));
    }

    public function test_super_admin_can_approve_pending_registration_entity(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $group = Group::query()->where('code', 'organizations')->firstOrFail();

        $user = User::query()->create([
            'name' => 'Review Org',
            'username' => 'review-org',
            'email' => 'review-org@example.com',
            'phone' => '0794444000',
            'status' => 'pending_review',
            'registration_type' => 'company',
            'password' => Hash::make('password123'),
        ]);

        $entity = Entity::query()->create([
            'group_id' => $group->getKey(),
            'name_en' => 'Review Org',
            'name_ar' => 'Review Org',
            'registration_no' => 'REV-001',
            'email' => 'review-org@example.com',
            'phone' => '0794444000',
            'status' => 'pending_review',
            'registration_type' => 'company',
            'metadata' => [
                'address' => 'Amman',
                'registration_document_path' => 'registration-documents/company/license.pdf',
            ],
        ]);

        $entity->users()->attach($user->getKey(), [
            'is_primary' => true,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        app(PermissionRegistrar::class)->setPermissionsTeamId($entity->getKey());
        $user->assignRole('applicant_owner');
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);

        $response = $this->actingAs($admin)->post(route('admin.entities.review', $entity), [
            'decision' => 'approve',
            'note' => 'Registration approved.',
        ]);

        $response->assertRedirect(route('admin.entities.show', $entity));

        $this->assertDatabaseHas('entities', [
            'id' => $entity->getKey(),
            'status' => 'active',
        ]);

        $this->assertDatabaseHas('users', [
            'id' => $user->getKey(),
            'status' => 'active',
        ]);

        $entity->refresh();
        $this->assertSame('approve', data_get($entity->metadata, 'review.decision'));
        $this->assertCount(1, data_get($entity->metadata, 'review_history', []));
    }

    public function test_rfc_admin_can_approve_pending_registration_entity(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'ref@ref.test')->firstOrFail();
        $group = Group::query()->where('code', 'organizations')->firstOrFail();

        $user = User::query()->create([
            'name' => 'RFC Review Org',
            'username' => 'rfc-review-org',
            'email' => 'rfc-review-org@example.com',
            'phone' => '0794444111',
            'status' => 'pending_review',
            'registration_type' => 'company',
            'password' => Hash::make('password123'),
        ]);

        $entity = Entity::query()->create([
            'group_id' => $group->getKey(),
            'name_en' => 'RFC Review Org',
            'name_ar' => 'RFC Review Org',
            'registration_no' => 'REV-RFC-001',
            'email' => 'rfc-review-org@example.com',
            'phone' => '0794444111',
            'status' => 'pending_review',
            'registration_type' => 'company',
            'metadata' => [
                'address' => 'Amman',
                'registration_document_path' => 'registration-documents/company/license.pdf',
            ],
        ]);

        $entity->users()->attach($user->getKey(), [
            'is_primary' => true,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        app(PermissionRegistrar::class)->setPermissionsTeamId($entity->getKey());
        $user->assignRole('applicant_owner');
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);

        $response = $this->actingAs($admin)->post(route('admin.entities.review', $entity), [
            'decision' => 'approve',
            'note' => 'Registration approved by RFC.',
        ]);

        $response->assertRedirect(route('admin.entities.show', $entity));

        $this->assertDatabaseHas('entities', [
            'id' => $entity->getKey(),
            'status' => 'active',
        ]);

        $this->assertDatabaseHas('users', [
            'id' => $user->getKey(),
            'status' => 'active',
        ]);
    }

    public function test_review_history_is_appended_on_multiple_review_actions(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $group = Group::query()->where('code', 'organizations')->firstOrFail();

        $user = User::query()->create([
            'name' => 'History Org',
            'username' => 'history-org',
            'email' => 'history-org@example.com',
            'phone' => '0798888000',
            'status' => 'pending_review',
            'registration_type' => 'ngo',
            'password' => Hash::make('password123'),
        ]);

        $entity = Entity::query()->create([
            'group_id' => $group->getKey(),
            'name_en' => 'History Org',
            'name_ar' => 'History Org',
            'registration_no' => 'HIS-100',
            'email' => 'history-org@example.com',
            'phone' => '0798888000',
            'status' => 'pending_review',
            'registration_type' => 'ngo',
        ]);

        $entity->users()->attach($user->getKey(), [
            'is_primary' => true,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        $this->actingAs($admin)->post(route('admin.entities.review', $entity), [
            'decision' => 'needs_completion',
            'note' => 'First note',
        ])->assertRedirect(route('admin.entities.show', $entity));

        $entity->refresh()->forceFill(['status' => 'pending_review'])->save();
        $user->refresh()->forceFill(['status' => 'pending_review'])->save();

        $this->actingAs($admin)->post(route('admin.entities.review', $entity), [
            'decision' => 'approve',
            'note' => 'Second note',
        ])->assertRedirect(route('admin.entities.show', $entity));

        $entity->refresh();

        $this->assertSame('approve', data_get($entity->metadata, 'review.decision'));
        $this->assertSame('Second note', data_get($entity->metadata, 'review.note'));
        $this->assertCount(2, data_get($entity->metadata, 'review_history', []));
        $this->assertSame('First note', data_get($entity->metadata, 'review_history.0.note'));
        $this->assertSame('Second note', data_get($entity->metadata, 'review_history.1.note'));
    }

    public function test_resolved_registration_cannot_be_changed_by_a_stale_review_submission(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);
        Notification::fake();

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $group = Group::query()->where('code', 'organizations')->firstOrFail();
        $owner = User::factory()->create([
            'status' => 'pending_review',
            'registration_type' => 'ngo',
        ]);
        $entity = Entity::query()->create([
            'group_id' => $group->getKey(),
            'name_en' => 'Concurrent Review NGO',
            'name_ar' => 'Concurrent Review NGO',
            'registration_no' => 'CONCURRENT-100',
            'status' => 'pending_review',
            'registration_type' => 'ngo',
        ]);
        $entity->users()->attach($owner->getKey(), [
            'is_primary' => true,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        $this->actingAs($admin)->post(route('admin.entities.review', $entity), [
            'decision' => 'approve',
            'note' => 'Approved by the first reviewer.',
        ])->assertRedirect(route('admin.entities.show', $entity));

        $this->actingAs($admin)
            ->from(route('admin.entities.show', $entity))
            ->post(route('admin.entities.review', $entity), [
                'decision' => 'reject',
                'note' => 'Stale second decision.',
            ])
            ->assertRedirect(route('admin.entities.show', $entity))
            ->assertSessionHasErrors('decision');

        $entity->refresh();
        $this->assertSame('active', $entity->status);
        $this->assertSame('active', $owner->fresh()->status);
        $this->assertCount(1, data_get($entity->metadata, 'review_history', []));
        $this->assertSame('approve', data_get($entity->metadata, 'review.decision'));
    }

    public function test_registration_identifiers_are_immutable_for_all_applicant_types(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $individuals = Group::query()->where('code', 'individuals')->firstOrFail();
        $organizations = Group::query()->where('code', 'organizations')->firstOrFail();
        $student = Entity::query()->create([
            'group_id' => $individuals->getKey(),
            'name_en' => 'Verified Student',
            'name_ar' => 'Verified Student',
            'national_id' => '9981051142',
            'status' => 'active',
            'registration_type' => 'student',
        ]);
        $company = Entity::query()->create([
            'group_id' => $organizations->getKey(),
            'name_en' => 'Verified Company',
            'name_ar' => 'Verified Company',
            'registration_no' => '101021035',
            'status' => 'active',
            'registration_type' => 'company',
        ]);
        $ngo = Entity::query()->create([
            'group_id' => $organizations->getKey(),
            'name_en' => 'Manual NGO',
            'name_ar' => 'Manual NGO',
            'registration_no' => 'NGO-OLD',
            'status' => 'active',
            'registration_type' => 'ngo',
        ]);
        $school = Entity::query()->create([
            'group_id' => $organizations->getKey(),
            'name_en' => 'Registered School',
            'name_ar' => 'Registered School',
            'registration_no' => 'SCHOOL-OLD',
            'status' => 'active',
            'registration_type' => 'school',
        ]);

        $entityPayload = static fn (Entity $record): array => [
            'group_id' => $record->group_id,
            'code' => $record->code,
            'name_en' => $record->name_en,
            'name_ar' => $record->name_ar,
            'registration_no' => $record->registration_no,
            'national_id' => $record->national_id,
            'email' => $record->email,
            'phone' => $record->phone,
            'status' => $record->status,
            'address' => '',
            'description' => '',
        ];

        $this->actingAs($admin)
            ->from(route('admin.entities.show', $student))
            ->post(route('admin.entities.update', $student), [
                ...$entityPayload($student),
                'national_id' => '9981051143',
            ])
            ->assertSessionHasErrors('national_id');
        $this->assertSame('9981051142', $student->fresh()->national_id);

        $this->actingAs($admin)
            ->from(route('admin.entities.show', $company))
            ->post(route('admin.entities.update', $company), [
                ...$entityPayload($company),
                'registration_no' => '101021036',
            ])
            ->assertSessionHasErrors('registration_no');
        $this->assertSame('101021035', $company->fresh()->registration_no);

        $this->actingAs($admin)
            ->from(route('admin.entities.show', $company))
            ->post(route('admin.entities.status', $company), ['status' => 'rejected'])
            ->assertSessionHasErrors('status');
        $this->assertSame('active', $company->fresh()->status);

        $this->actingAs($admin)
            ->from(route('admin.entities.show', $ngo))
            ->post(route('admin.entities.update', $ngo), [
                ...$entityPayload($ngo),
                'registration_no' => 'NGO-NEW',
            ])
            ->assertSessionHasErrors('registration_no');
        $this->assertSame('NGO-OLD', $ngo->fresh()->registration_no);

        $this->actingAs($admin)
            ->from(route('admin.entities.show', $school))
            ->post(route('admin.entities.update', $school), [
                ...$entityPayload($school),
                'registration_no' => 'SCHOOL-NEW',
            ])
            ->assertSessionHasErrors('registration_no');
        $this->assertSame('SCHOOL-OLD', $school->fresh()->registration_no);

        $this->assertFalse(ProfileChangeRequests::officialFields($student)['national_id']['mutable']);
        $this->assertFalse(ProfileChangeRequests::officialFields($company)['registration_no']['mutable']);
        $this->assertFalse(ProfileChangeRequests::officialFields($ngo)['registration_no']['mutable']);
        $this->assertFalse(ProfileChangeRequests::officialFields($school)['registration_no']['mutable']);

        $studentUser = User::factory()->create([
            'username' => 'verified-student-user',
            'national_id' => '9981051144',
            'status' => 'active',
            'registration_type' => 'student',
        ]);

        $this->actingAs($admin)
            ->from(route('admin.users.show', $studentUser))
            ->post(route('admin.users.update', $studentUser), [
                'name' => $studentUser->name,
                'username' => $studentUser->username,
                'email' => $studentUser->email,
                'national_id' => '9981051145',
                'phone' => $studentUser->phone,
                'status' => $studentUser->status,
            ])
            ->assertSessionHasErrors('national_id');
        $this->assertSame('9981051144', $studentUser->fresh()->national_id);
    }

    public function test_review_decision_sends_completion_notification_with_signed_link(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);
        Notification::fake();

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $group = Group::query()->where('code', 'organizations')->firstOrFail();

        $owner = User::query()->create([
            'name' => 'NGO Primary Owner',
            'username' => 'ngo-primary-owner',
            'email' => 'ngo-primary@example.com',
            'phone' => '0799555000',
            'status' => 'pending_review',
            'registration_type' => 'ngo',
            'password' => Hash::make('password123'),
        ]);

        $entity = Entity::query()->create([
            'group_id' => $group->getKey(),
            'name_en' => 'Notification NGO',
            'name_ar' => 'Notification NGO',
            'registration_no' => 'NGO-NTF-1',
            'email' => 'ngo-primary@example.com',
            'phone' => '0799555000',
            'status' => 'pending_review',
            'registration_type' => 'ngo',
        ]);

        $entity->users()->attach($owner->getKey(), [
            'is_primary' => true,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        $this->actingAs($admin)->post(route('admin.entities.review', $entity), [
            'decision' => 'needs_completion',
            'note' => 'Please update the attached NGO registration file.',
        ])->assertRedirect(route('admin.entities.show', $entity));

        Notification::assertSentTo(
            $owner,
            RegistrationCompletionRequestedNotification::class,
            function (RegistrationCompletionRequestedNotification $notification, array $channels) use ($owner, $entity): bool {
                $this->assertContains('database', $channels);
                $this->assertContains('mail', $channels);
                $this->assertContains(SmsNotificationChannel::class, $channels);

                $payload = $notification->toArray($owner);

                $this->assertSame('registration_completion_requested', data_get($payload, 'type_key'));
                $this->assertStringContainsString('/en/registration/link/'.$entity->getKey().'/complete?', (string) data_get($payload, 'url'));

                return true;
            }
        );
    }

    public function test_review_rejection_sends_registration_rejected_notification(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);
        Notification::fake();

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $group = Group::query()->where('code', 'organizations')->firstOrFail();

        $owner = User::query()->create([
            'name' => 'Rejected Primary Owner',
            'username' => 'rejected-primary-owner',
            'email' => 'rejected-primary@example.com',
            'phone' => '0799555111',
            'status' => 'pending_review',
            'registration_type' => 'company',
            'password' => Hash::make('password123'),
        ]);

        $entity = Entity::query()->create([
            'group_id' => $group->getKey(),
            'name_en' => 'Rejected Company',
            'name_ar' => 'Rejected Company',
            'registration_no' => 'CO-REJ-1',
            'email' => 'rejected-primary@example.com',
            'phone' => '0799555111',
            'status' => 'pending_review',
            'registration_type' => 'company',
        ]);

        $entity->users()->attach($owner->getKey(), [
            'is_primary' => true,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        $this->actingAs($admin)->post(route('admin.entities.review', $entity), [
            'decision' => 'reject',
            'note' => 'The uploaded commercial record is not valid.',
        ])->assertRedirect(route('admin.entities.show', $entity));

        Notification::assertSentTo(
            $owner,
            RegistrationCompletionRequestedNotification::class,
            function (RegistrationCompletionRequestedNotification $notification, array $channels) use ($owner, $entity): bool {
                $this->assertContains('database', $channels);
                $this->assertContains('mail', $channels);
                $this->assertContains(SmsNotificationChannel::class, $channels);

                $payload = $notification->toArray($owner);

                $this->assertSame('registration_rejected', data_get($payload, 'type_key'));
                $this->assertStringContainsString('/en/registration/link/'.$entity->getKey().'/complete?', (string) data_get($payload, 'url'));

                return true;
            }
        );
    }

    public function test_review_approval_sends_registration_approved_notification(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);
        Notification::fake();

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $group = Group::query()->where('code', 'organizations')->firstOrFail();

        $owner = User::query()->create([
            'name' => 'Company Primary Owner',
            'username' => 'company-primary-owner',
            'email' => 'company-primary@example.com',
            'phone' => '0799444000',
            'status' => 'pending_review',
            'registration_type' => 'company',
            'password' => Hash::make('password123'),
        ]);

        $entity = Entity::query()->create([
            'group_id' => $group->getKey(),
            'name_en' => 'Approved Company',
            'name_ar' => 'Approved Company',
            'registration_no' => 'CO-APR-1',
            'email' => 'company-primary@example.com',
            'phone' => '0799444000',
            'status' => 'pending_review',
            'registration_type' => 'company',
        ]);

        $entity->users()->attach($owner->getKey(), [
            'is_primary' => true,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        $this->actingAs($admin)->post(route('admin.entities.review', $entity), [
            'decision' => 'approve',
            'note' => 'All registration details are valid.',
        ])->assertRedirect(route('admin.entities.show', $entity));

        Notification::assertSentTo(
            $owner,
            RegistrationApprovedNotification::class,
            function (RegistrationApprovedNotification $notification, array $channels) use ($owner): bool {
                $this->assertContains('database', $channels);
                $this->assertContains('mail', $channels);
                $this->assertContains(SmsNotificationChannel::class, $channels);

                $payload = $notification->toArray($owner);

                $this->assertSame('registration_approved', data_get($payload, 'type_key'));
                $this->assertSame('dashboard', data_get($payload, 'route_name'));

                return true;
            }
        );
    }

    public function test_super_admin_can_see_saved_registration_details_on_entity_page(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $group = Group::query()->where('code', 'organizations')->firstOrFail();

        $owner = User::query()->create([
            'name' => 'NGO Owner',
            'username' => 'ngo-owner',
            'email' => 'ngo-owner@example.com',
            'phone' => '0795555000',
            'status' => 'pending_review',
            'registration_type' => 'ngo',
            'password' => Hash::make('password123'),
        ]);

        $entity = Entity::query()->create([
            'group_id' => $group->getKey(),
            'name_en' => 'Cultural NGO',
            'name_ar' => 'Cultural NGO',
            'registration_no' => 'NGO-100',
            'email' => 'ngo@example.com',
            'phone' => '0795555111',
            'status' => 'needs_completion',
            'registration_type' => 'ngo',
            'metadata' => [
                'address' => 'Amman, Jordan',
                'description' => 'Community cinema workshops.',
                'registration_document_path' => 'registration-documents/ngo/certificate.pdf',
                'registration_document_name' => 'certificate.pdf',
                'registration_document_mime' => 'application/pdf',
                'review' => [
                    'decision' => 'needs_completion',
                    'note' => 'Please upload a clearer certificate scan.',
                    'reviewed_at' => '2026-04-11 10:30:00',
                    'reviewed_by_user_id' => $admin->getKey(),
                ],
            ],
        ]);

        $entity->users()->attach($owner->getKey(), [
            'is_primary' => true,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        $response = $this->actingAs($admin)->get(route('admin.entities.show', $entity));

        $response
            ->assertOk()
            ->assertSee('admin-entity-members-table', false)
            ->assertSee('admin-entity-review-history-table', false)
            ->assertSeeText('Registration Details')
            ->assertSeeText('Community cinema workshops.')
            ->assertSeeText('certificate.pdf')
            ->assertSeeText('application/pdf')
            ->assertSeeText('NGO Owner')
            ->assertSeeText('ngo-owner@example.com')
            ->assertSeeText('Please upload a clearer certificate scan.')
            ->assertSeeText('superadmin@rfc.local');
    }

    public function test_super_admin_can_see_saved_registration_details_on_user_page(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $group = Group::query()->where('code', 'organizations')->firstOrFail();

        $user = User::query()->create([
            'name' => 'Company Owner',
            'username' => 'company-owner',
            'email' => 'company-owner@example.com',
            'phone' => '0796666000',
            'status' => 'pending_review',
            'registration_type' => 'company',
            'password' => Hash::make('password123'),
        ]);

        $entity = Entity::query()->create([
            'group_id' => $group->getKey(),
            'name_en' => 'Studio One',
            'name_ar' => 'Studio One',
            'registration_no' => 'CO-700',
            'email' => 'studio@example.com',
            'phone' => '0796666111',
            'status' => 'needs_completion',
            'registration_type' => 'company',
            'metadata' => [
                'address' => 'Amman Media City',
                'description' => 'Feature film production.',
                'registration_document_path' => 'registration-documents/company/license.pdf',
                'registration_document_name' => 'license.pdf',
                'registration_document_mime' => 'application/pdf',
                'review' => [
                    'decision' => 'needs_completion',
                    'note' => 'Please update the trade license copy.',
                    'reviewed_at' => '2026-04-11 13:20:00',
                    'reviewed_by_user_id' => $admin->getKey(),
                ],
            ],
        ]);

        $user->entities()->attach($entity->getKey(), [
            'is_primary' => true,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        $response = $this->actingAs($admin)->get(route('admin.users.show', $user));

        $response
            ->assertOk()
            ->assertSee('admin-user-show-layout', false)
            ->assertSee('admin-user-memberships-table', false)
            ->assertSeeText('Registration and Entity Details')
            ->assertSeeText('Studio One')
            ->assertSeeText('CO-700')
            ->assertSeeText('Amman Media City')
            ->assertSeeText('Feature film production.')
            ->assertSeeText('license.pdf')
            ->assertSeeText('application/pdf')
            ->assertSeeText('Please update the trade license copy.')
            ->assertSeeText('superadmin@rfc.local');

        $this->assertSame(2, substr_count($response->getContent(), 'data-admin-user-password-toggle aria-label='));
    }

    public function test_super_admin_can_update_and_soft_delete_user(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $user = User::query()->where('email', 'authority.manager@example.com')->first();

        if (! $user) {
            $entity = Entity::query()->where('code', 'ministry-of-interior')->firstOrFail();

            $createResponse = $this->actingAs($admin)->post(route('admin.users.store'), [
                'name' => 'Authority Manager',
                'username' => 'authority_manager',
                'email' => 'authority.manager@example.com',
                'national_id' => '1111222233',
                'phone' => '0797777000',
                'password' => 'Authority@123',
                'password_confirmation' => 'Authority@123',
                'entity_id' => $entity->getKey(),
                'roles' => ['authority_approver'],
                'job_title' => 'Director',
                'is_primary' => 1,
            ]);

            $createResponse->assertRedirect(route('admin.users.index'));
            $user = User::query()->where('email', 'authority.manager@example.com')->firstOrFail();
        }

        $updateResponse = $this->actingAs($admin)->post(route('admin.users.update', $user->getKey()), [
            'name' => 'Authority Manager Updated',
            'username' => 'authority_manager_updated',
            'email' => 'authority.manager.updated@example.com',
            'national_id' => '1111222233',
            'phone' => '0797777000',
            'status' => 'inactive',
        ]);

        $updateResponse->assertRedirect(route('admin.users.show', $user->getKey()));

        $this->assertDatabaseHas('users', [
            'id' => $user->getKey(),
            'name' => 'Authority Manager Updated',
            'status' => 'inactive',
        ]);

        $deleteResponse = $this->actingAs($admin)->post(route('admin.users.delete', $user->getKey()));
        $deleteResponse->assertRedirect(route('admin.users.index'));

        $this->assertSoftDeleted('users', [
            'id' => $user->getKey(),
        ]);
    }

    public function test_super_admin_can_update_user_password_without_profile_fields(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $user = User::factory()->create([
            'name' => 'Password Target',
            'username' => 'password_target',
            'email' => 'password.target@example.com',
            'password' => Hash::make('OldPassword123!'),
            'status' => 'active',
        ]);

        $response = $this->actingAs($admin)->post(route('admin.users.password', $user->getKey()), [
            'password' => 'NewPassword123!',
            'password_confirmation' => 'NewPassword123!',
        ]);

        $response->assertRedirect(route('admin.users.show', $user->getKey()));
        $this->assertTrue(Hash::check('NewPassword123!', $user->fresh()->password));
    }

    public function test_profile_update_does_not_change_user_password(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $user = User::factory()->create([
            'name' => 'Profile Password Target',
            'username' => 'profile_password_target',
            'email' => 'profile.password.target@example.com',
            'password' => Hash::make('OriginalPassword123!'),
            'status' => 'active',
        ]);

        $response = $this->actingAs($admin)->post(route('admin.users.update', $user->getKey()), [
            'name' => 'Profile Password Target Updated',
            'username' => 'profile_password_target',
            'email' => 'profile.password.target@example.com',
            'national_id' => null,
            'phone' => null,
            'status' => 'active',
            'password' => 'IgnoredPassword123!',
            'password_confirmation' => 'IgnoredPassword123!',
        ]);

        $response->assertRedirect(route('admin.users.show', $user->getKey()));
        $this->assertTrue(Hash::check('OriginalPassword123!', $user->fresh()->password));
        $this->assertFalse(Hash::check('IgnoredPassword123!', $user->fresh()->password));
    }

    public function test_super_admin_can_restore_soft_deleted_user(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $user = User::query()->create([
            'name' => 'Restore User',
            'username' => 'restore-user',
            'email' => 'restore-user@example.com',
            'national_id' => '1234500000',
            'phone' => '0791234500',
            'status' => 'inactive',
            'password' => Hash::make('password123'),
        ]);
        $user->delete();

        $response = $this->actingAs($admin)->post(route('admin.users.restore', $user->getKey()));
        $response->assertRedirect(route('admin.users.show', $user->getKey()));

        $this->assertDatabaseHas('users', [
            'id' => $user->getKey(),
            'status' => 'active',
            'deleted_at' => null,
        ]);
    }

    public function test_super_admin_can_soft_delete_and_restore_entity(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $entity = Entity::query()->where('code', 'ministry-of-interior')->firstOrFail();

        $deleteResponse = $this->actingAs($admin)->post(route('admin.entities.delete', $entity->getKey()));
        $deleteResponse->assertRedirect(route('admin.entities.index'));

        $this->assertSoftDeleted('entities', [
            'id' => $entity->getKey(),
        ]);

        $restoreResponse = $this->actingAs($admin)->post(route('admin.entities.restore', $entity->getKey()));
        $restoreResponse->assertRedirect(route('admin.entities.show', $entity->getKey()));

        $this->assertDatabaseHas('entities', [
            'id' => $entity->getKey(),
            'deleted_at' => null,
        ]);
    }

    private function createReportableApplication(): Application
    {
        $group = Group::query()->where('code', 'organizations')->firstOrFail();
        $entity = Entity::query()->create([
            'group_id' => $group->getKey(),
            'name_en' => 'Analytics Studio',
            'name_ar' => 'Analytics Studio',
            'registration_no' => 'AN-100',
            'email' => 'analytics@example.test',
            'phone' => '0791000000',
            'status' => 'active',
            'registration_type' => 'company',
        ]);
        $user = User::query()->create([
            'name' => 'Analytics Producer',
            'username' => 'analytics-producer',
            'email' => 'analytics-producer@example.test',
            'phone' => '0791000001',
            'status' => 'active',
            'registration_type' => 'company',
            'password' => Hash::make('Applicant@123'),
        ]);
        $authority = Entity::query()->where('code', 'public-security-directorate')->firstOrFail();

        $application = Application::query()->create([
            'code' => 'REQ-REPORT-001',
            'entity_id' => $entity->getKey(),
            'submitted_by_user_id' => $user->getKey(),
            'project_name' => 'Desert Dreams Analytics',
            'project_nationality' => 'jordanian',
            'work_category' => 'feature_film',
            'release_method' => 'cinema',
            'planned_start_date' => '2026-06-20',
            'planned_end_date' => '2026-07-05',
            'estimated_crew_count' => 24,
            'estimated_budget' => 90000,
            'project_summary' => 'Analytics production sample.',
            'status' => 'under_review',
            'current_stage' => 'authority_review',
            'submitted_at' => '2026-06-15 10:00:00',
            'metadata' => [
                'project' => [
                    'work_categories' => ['feature_film'],
                    'release_methods' => ['cinema'],
                ],
                'schedule' => [
                    'phases' => [
                        'shooting' => ['start_date' => '2026-06-20', 'end_date' => '2026-07-05'],
                        'wrap' => ['start_date' => '2026-07-06', 'end_date' => '2026-07-08'],
                    ],
                ],
                'budget' => [
                    'local_spend_estimate' => 45000,
                ],
                'annex' => [
                    'filming_locations' => [
                        [
                            'governorate' => 'amman',
                            'location_name' => 'Citadel',
                            'nature' => 'Historic public location',
                            'location_type' => 'public_locations',
                            'start_date' => '2026-06-28',
                            'end_date' => '2026-07-02',
                        ],
                        [
                            'governorate' => 'irbid',
                            'location_name' => 'Irbid University',
                            'nature' => 'University campus',
                            'location_type' => 'universities',
                            'start_date' => '2026-07-10',
                            'end_date' => '2026-07-12',
                        ],
                    ],
                    'cast_crew' => [
                        [
                            'name' => 'Sara Haddad',
                            'role' => 'Producer',
                            'nationality' => 'jordanian',
                            'gender' => 'female',
                            'birth_date' => '1991-03-01',
                            'identity_number' => '1234567890',
                        ],
                        [
                            'name' => 'John Smith',
                            'role' => 'DOP',
                            'nationality' => 'american',
                            'gender' => 'male',
                            'birth_date' => '1989-03-01',
                            'identity_number' => 'P-200',
                        ],
                    ],
                    'imported_equipment' => [
                        [
                            'transport_group' => 'shipping',
                            'item' => 'Camera Package',
                            'classification' => 'camera',
                            'quantity' => 2,
                            'total_value' => 10000,
                        ],
                    ],
                ],
            ],
        ]);

        ApplicationAuthorityApproval::query()->create([
            'application_id' => $application->getKey(),
            'authority_code' => 'public_security',
            'entity_id' => $authority->getKey(),
            'status' => 'pending',
        ]);

        ApplicationWrapReport::query()->create([
            'application_id' => $application->getKey(),
            'submitted_by_user_id' => $user->getKey(),
            'status' => 'submitted',
            'payload' => [
                'production_types' => ['feature_film'],
                'local_crew_count' => 12,
                'foreign_crew_count' => 4,
                'total_local_spending_jod' => 80000,
            ],
            'submitted_at' => '2026-07-09 10:00:00',
        ]);

        return $application;
    }
}
