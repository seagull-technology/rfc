<?php

namespace Tests\Feature;

use App\Models\Entity;
use App\Models\Group;
use App\Models\ScoutingRequest;
use App\Models\User;
use Database\Seeders\AccessControlSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\ChecksStudentRequestEligibility;
use Tests\Concerns\ChecksSubmissionDelivery;
use Tests\TestCase;

class ScoutingRequestFlowTest extends TestCase
{
    use ChecksStudentRequestEligibility;
    use ChecksSubmissionDelivery;
    use RefreshDatabase;

    public function test_scouting_create_page_uses_template_form_shell(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        [$user] = $this->createApplicantContext();

        $response = $this->actingAs($user)->get(route('scouting-requests.create'));

        $response
            ->assertOk()
            ->assertSeeText(__('app.scouting.create_title'))
            ->assertSeeText(__('app.scouting.producer_tab'))
            ->assertDontSeeText(__('app.scouting.responsible_person_tab'))
            ->assertDontSee('name="responsible_person_name"', false)
            ->assertSeeText(__('app.scouting.locations_tab'))
            ->assertSee('data-page-validation-message=', false)
            ->assertSee('name="project_name"', false)
            ->assertSee('required', false)
            ->assertSee('data-scouting-wizard-previous', false)
            ->assertSee('data-scouting-wizard-next', false)
            ->assertSee('value="egyptian"', false)
            ->assertSeeText('Animation')
            ->assertSee('data-scout-governorate-select', false)
            ->assertSee('data-scout-location-type-select', false)
            ->assertSeeText('Location type')
            ->assertSeeText('Location nature description');
    }

    public function test_scouting_form_validates_location_type_against_selected_governorate(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        [$user] = $this->createApplicantContext();

        $this
            ->from(route('scouting-requests.create'))
            ->actingAs($user)
            ->post(route('scouting-requests.store'), $this->scoutingPayload([
                'locations' => [
                    [
                        'governorate' => 'amman',
                        'location_type' => 'petra',
                        'location_name' => 'Impossible Petra Location',
                        'google_map_url' => 'https://maps.google.com/impossible',
                        'location_description' => 'Petra is not available under Amman.',
                        'start_date' => '2026-05-01',
                        'end_date' => '2026-05-02',
                    ],
                ],
            ]))
            ->assertRedirect(route('scouting-requests.create'))
            ->assertSessionHasErrors('locations.0.location_type');
    }

    public function test_arabic_scouting_validation_messages_use_localized_field_names(): void
    {
        $this->refreshApplicationWithLocale('ar');
        $this->seed(AccessControlSeeder::class);

        [$user] = $this->createApplicantContext();

        $this
            ->from(route('scouting-requests.create'))
            ->actingAs($user)
            ->post(route('scouting-requests.store'), [])
            ->assertRedirect(route('scouting-requests.create'))
            ->assertSessionHasErrors('project_name');

        $errors = session('errors')->get('project_name');

        $this->assertNotEmpty($errors);
        $this->assertStringContainsString('اسم المشروع', $errors[0]);
        $this->assertStringNotContainsString('project name', $errors[0]);
    }

    public function test_scouting_directory_uses_template_table_shell(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        [$user] = $this->createApplicantContext();

        $response = $this->actingAs($user)->get(route('scouting-requests.index'));

        $response
            ->assertOk()
            ->assertSee('streamit-wraper-table', false)
            ->assertSee('scouting-request-table', false)
            ->assertSeeText(__('app.scouting.title'))
            ->assertSeeText(__('app.scouting.open_requests'));
    }

    public function test_applicant_can_create_and_submit_scouting_request(): void
    {
        Storage::fake('local');

        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        [$user, $entity] = $this->createApplicantContext();

        $response = $this->actingAs($user)->post(route('scouting-requests.store'), $this->scoutingPayload());

        $requestRecord = ScoutingRequest::query()->firstOrFail();

        $response->assertRedirect(route('scouting-requests.show', $requestRecord));

        $this->assertDatabaseHas('scouting_requests', [
            'id' => $requestRecord->getKey(),
            'entity_id' => $entity->getKey(),
            'submitted_by_user_id' => $user->getKey(),
            'project_name' => 'Border Light',
            'status' => 'draft',
        ]);
        $this->assertSame('065555555', data_get($requestRecord->metadata, 'producer.producer_phone'));
        $this->assertSame('065555556', data_get($requestRecord->metadata, 'producer.producer_fax'));
        $this->assertSame('Coordinator', data_get($requestRecord->metadata, 'producer.liaison_job_title'));
        $this->assertSame('archaeological_sites', data_get($requestRecord->metadata, 'locations.0.location_type'));
        $this->assertSame('Historic hilltop ruins.', data_get($requestRecord->metadata, 'locations.0.location_description'));

        Storage::disk('local')->assertExists($requestRecord->story_file_path);

        $submitResponse = $this->actingAs($user)->post(route('scouting-requests.submit', $requestRecord));

        $submitResponse->assertRedirect(route('scouting-requests.show', $requestRecord));

        $this->assertDatabaseHas('scouting_requests', [
            'id' => $requestRecord->getKey(),
            'status' => 'submitted',
        ]);
        $this->assertTrue($admin->fresh()->unreadNotifications->contains(
            fn ($notification) => data_get($notification->data, 'type_key') === 'scouting_submitted'
        ));
    }

    public function test_optional_scouting_fields_can_be_omitted_when_creating_and_updating(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);
        Storage::fake('local');
        [$user, $entity] = $this->createApplicantContext();
        $payload = $this->scoutingPayload();

        foreach (['production_start_date', 'production_end_date', 'story_text', 'production_type_other'] as $field) {
            unset($payload[$field]);
        }

        $response = $this->actingAs($user)->post(route('scouting-requests.store'), $payload);
        $response->assertStatus(302)->assertSessionHasNoErrors();
        $record = ScoutingRequest::query()->where('entity_id', $entity->getKey())->firstOrFail();
        $response->assertRedirect(route('scouting-requests.show', $record));
        $this->assertNull($record->production_start_date);
        $this->assertNull($record->production_end_date);
        $this->assertNull($record->story_text);
        $this->assertNull(data_get($record->metadata, 'production.type_other'));

        unset($payload['story_file']);
        $payload['project_name'] = 'Updated without optional fields';
        $this->actingAs($user)->post(route('scouting-requests.update', $record), $payload)
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('scouting-requests.show', $record));
        $record->refresh();

        $this->assertSame('Updated without optional fields', $record->project_name);
        $this->assertSame('draft', $record->status);
        $this->assertNull($record->production_start_date);
        $this->assertNull($record->production_end_date);
        $this->assertNull($record->story_text);
        $this->assertNull(data_get($record->metadata, 'production.type_other'));
    }

    public function test_applicant_dashboard_displays_live_scouting_request_data(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        [$user, $entity] = $this->createApplicantContext();

        ScoutingRequest::query()->create([
            'code' => 'SCOUT-00001',
            'entity_id' => $entity->getKey(),
            'submitted_by_user_id' => $user->getKey(),
            'project_name' => 'Scout Dashboard Request',
            'project_nationality' => 'jordanian',
            'status' => 'submitted',
            'submitted_at' => now(),
            'metadata' => [
                'producer' => [
                    'producer_name' => 'Local Producer',
                    'producer_nationality' => 'jordanian',
                    'production_company_name' => 'Applicant Studio',
                    'producer_email' => 'producer@example.com',
                    'contact_address' => 'Amman',
                    'liaison_name' => 'Liaison',
                    'liaison_email' => 'liaison@example.com',
                    'liaison_mobile' => '0799999999',
                ],
                'production' => [
                    'types' => ['documentary'],
                ],
                'locations' => [],
                'crew' => [],
            ],
        ]);

        ScoutingRequest::query()->create([
            'code' => 'SCOUT-00002',
            'entity_id' => $entity->getKey(),
            'submitted_by_user_id' => $user->getKey(),
            'project_name' => 'Scout Draft Follow-up',
            'project_nationality' => 'jordanian',
            'status' => 'draft',
            'metadata' => [
                'producer' => [
                    'producer_name' => 'Local Producer',
                ],
                'locations' => [],
                'crew' => [],
            ],
        ]);

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response
            ->assertOk()
            ->assertSeeText('Production requests')
            ->assertSeeText('Scouting requests')
            ->assertSeeText('Scout Dashboard Request')
            ->assertSeeText('Scout Draft Follow-up')
            ->assertSeeText('Draft')
            ->assertSeeText('Submitted');
    }

    public function test_super_admin_can_export_filtered_scouting_directory(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        [$user, $entity] = $this->createApplicantContext();

        ScoutingRequest::query()->create([
            'code' => 'SCOUT-10001',
            'entity_id' => $entity->getKey(),
            'submitted_by_user_id' => $user->getKey(),
            'project_name' => 'Export Scout Match',
            'project_nationality' => 'jordanian',
            'status' => 'submitted',
            'current_stage' => 'intake',
            'submitted_at' => now(),
            'metadata' => [
                'producer' => ['producer_name' => 'Local Producer'],
                'locations' => [],
                'crew' => [],
            ],
        ]);

        ScoutingRequest::query()->create([
            'code' => 'SCOUT-10002',
            'entity_id' => $entity->getKey(),
            'submitted_by_user_id' => $user->getKey(),
            'project_name' => 'Closed Scout Request',
            'project_nationality' => 'jordanian',
            'status' => 'approved',
            'current_stage' => 'approved',
            'submitted_at' => now(),
            'metadata' => [
                'producer' => ['producer_name' => 'Local Producer'],
                'locations' => [],
                'crew' => [],
            ],
        ]);

        $response = $this->actingAs($admin)->get(route('admin.scouting-requests.export', [
            'q' => 'Export Scout',
            'status' => 'submitted',
        ]));

        $response->assertOk();
        $content = $response->streamedContent();

        $this->assertStringContainsString('Export Scout Match', $content);
        $this->assertStringNotContainsString('Closed Scout Request', $content);
    }

    public function test_admin_scouting_directory_shows_workflow_checkpoints(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        [$user, $entity] = $this->createApplicantContext();

        ScoutingRequest::query()->create([
            'code' => 'SCOUT-20001',
            'entity_id' => $entity->getKey(),
            'submitted_by_user_id' => $user->getKey(),
            'project_name' => 'Needs Admin Review Scout',
            'project_nationality' => 'jordanian',
            'status' => 'submitted',
            'submitted_at' => now(),
            'metadata' => [
                'producer' => ['producer_name' => 'Local Producer'],
                'locations' => [],
                'crew' => [],
            ],
        ]);

        ScoutingRequest::query()->create([
            'code' => 'SCOUT-20002',
            'entity_id' => $entity->getKey(),
            'submitted_by_user_id' => $user->getKey(),
            'project_name' => 'Waiting Applicant Scout',
            'project_nationality' => 'jordanian',
            'status' => 'needs_clarification',
            'current_stage' => 'clarification',
            'submitted_at' => now(),
            'metadata' => [
                'producer' => ['producer_name' => 'Local Producer'],
                'locations' => [],
                'crew' => [],
            ],
        ]);

        $response = $this->actingAs($admin)->get(route('admin.scouting-requests.index'));

        $response
            ->assertOk()
            ->assertSee('admin-scouting-table', false)
            ->assertSeeText('Waiting for RFC decision')
            ->assertSeeText('Waiting on applicant')
            ->assertSeeText('Needs Admin Review Scout')
            ->assertSeeText('Waiting Applicant Scout');
    }

    public function test_super_admin_can_review_scouting_request_and_both_sides_can_exchange_correspondence(): void
    {
        Storage::fake('local');

        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        [$user] = $this->createApplicantContext();

        $this->actingAs($user)->post(route('scouting-requests.store'), $this->scoutingPayload());

        $requestRecord = ScoutingRequest::query()->firstOrFail();

        $this->actingAs($user)->post(route('scouting-requests.submit', $requestRecord));

        $adminIndex = $this->actingAs($admin)->get(route('admin.scouting-requests.index'));

        $adminIndex
            ->assertOk()
            ->assertSeeText('Border Light');

        $reviewResponse = $this->actingAs($admin)->post(route('admin.scouting-requests.review', $requestRecord), [
            'decision' => 'needs_clarification',
            'note' => 'Please clarify the locations schedule.',
        ]);

        $reviewResponse->assertRedirect(route('admin.scouting-requests.show', $requestRecord));

        $this->assertDatabaseHas('scouting_requests', [
            'id' => $requestRecord->getKey(),
            'status' => 'needs_clarification',
            'current_stage' => 'clarification',
            'review_note' => 'Please clarify the locations schedule.',
            'reviewed_by_user_id' => $admin->getKey(),
        ]);

        $this->assertDatabaseHas('scouting_request_status_histories', [
            'scouting_request_id' => $requestRecord->getKey(),
            'status' => 'needs_clarification',
            'note' => 'Please clarify the locations schedule.',
        ]);
        $this->assertTrue($user->fresh()->unreadNotifications->contains(
            fn ($notification) => data_get($notification->data, 'type_key') === 'scouting_status_changed'
        ));
        $statusNotification = $user->fresh()->unreadNotifications->firstWhere('data.type_key', 'scouting_status_changed');
        $this->assertSame('Waiting on applicant', data_get($statusNotification?->data, 'workflow_checkpoint_label'));

        $adminMessageResponse = $this->actingAs($admin)->post(route('admin.scouting-requests.correspondence.store', $requestRecord), [
            'subject' => 'Clarification Required',
            'message' => 'Please attach the final site timing and any route changes.',
            'attachment' => $this->fakePdf('clarification.pdf', 120),
        ]);

        $adminMessageResponse->assertRedirect(route('admin.scouting-requests.show', $requestRecord));

        $this->assertDatabaseHas('scouting_request_correspondences', [
            'scouting_request_id' => $requestRecord->getKey(),
            'sender_type' => 'admin',
            'subject' => 'Clarification Required',
        ]);
        $correspondenceNotification = $user->fresh()->unreadNotifications->firstWhere('data.type_key', 'scouting_correspondence');
        $this->assertSame('Waiting on applicant', data_get($correspondenceNotification?->data, 'workflow_checkpoint_label'));

        $showResponse = $this->actingAs($user)->get(route('scouting-requests.show', $requestRecord));

        $showResponse
            ->assertOk()
            ->assertSeeText('Clarification required')
            ->assertSee('streamit-wraper-table', false)
            ->assertSee('scouting-detail-table-scroll', false)
            ->assertSee('scouting-locations-table', false)
            ->assertSee('scouting-crew-table', false)
            ->assertSeeText('Review progress')
            ->assertSeeText('RFC is waiting for your clarification on this scouting request.')
            ->assertSeeText('Latest official step')
            ->assertSeeText('RFC correspondence: Clarification Required')
            ->assertSeeText('Next required step')
            ->assertSeeText('Review the note, update the request, and reply through official correspondence.')
            ->assertSeeText('Please clarify the locations schedule.')
            ->assertSeeText('Latest correspondence')
            ->assertSeeText('Clarification Required')
            ->assertSeeText('Please attach the final site timing and any route changes.');

        $adminShowResponse = $this->actingAs($admin)->get(route('admin.scouting-requests.show', $requestRecord));

        $adminShowResponse
            ->assertOk()
            ->assertSee('streamit-wraper-table', false)
            ->assertSee('scouting-detail-table-scroll', false)
            ->assertSee('scouting-locations-table', false)
            ->assertSee('scouting-crew-table', false)
            ->assertSeeText('Waiting for applicant clarification')
            ->assertSeeText('Latest correspondence')
            ->assertSeeText('Clarification Required')
            ->assertSeeText('Please attach the final site timing and any route changes.');

        $applicantReplyResponse = $this->actingAs($user)->post(route('scouting-requests.correspondence.store', $requestRecord), [
            'subject' => 'Updated Details',
            'message' => 'We updated the schedule and confirmed the locations.',
            'attachment' => $this->fakePdf('updated-schedule.pdf', 120),
        ]);

        $applicantReplyResponse->assertRedirect(route('scouting-requests.show', $requestRecord));

        $this->assertDatabaseHas('scouting_request_correspondences', [
            'scouting_request_id' => $requestRecord->getKey(),
            'sender_type' => 'applicant',
            'subject' => 'Updated Details',
        ]);

        $this->assertDatabaseHas('scouting_requests', [
            'id' => $requestRecord->getKey(),
            'status' => 'submitted',
            'current_stage' => 'intake',
        ]);

        $adminReplyNotification = $admin->fresh()->unreadNotifications->firstWhere('data.type_key', 'scouting_correspondence');

        $this->assertNotNull($adminReplyNotification);
        $this->assertSame('Waiting for RFC decision', data_get($adminReplyNotification?->data, 'workflow_checkpoint_label'));
        $this->assertTrue((bool) data_get($adminReplyNotification?->data, 'applicant_response_active'));
        $this->assertSame('Applicant response received', data_get($adminReplyNotification?->data, 'applicant_response_title'));
        $this->assertSame('Applicant sent correspondence: Updated Details', data_get($adminReplyNotification?->data, 'applicant_response_summary'));

        $adminIndexAfterReply = $this->actingAs($admin)->get(route('admin.scouting-requests.index'));

        $adminIndexAfterReply
            ->assertOk()
            ->assertSeeText('Applicant response received')
            ->assertSeeText('Applicant sent correspondence: Official Correspondence');

        $adminShowAfterReply = $this->actingAs($admin)->get(route('admin.scouting-requests.show', $requestRecord));

        $adminShowAfterReply
            ->assertOk()
            ->assertSeeText('Applicant response received')
            ->assertSeeText('Applicant sent correspondence: Updated Details');

        $dashboardAfterReply = $this->actingAs($admin)->get(route('admin.dashboard'));

        $dashboardAfterReply
            ->assertOk()
            ->assertSeeText('Applicant response received');
    }

    /**
     * @return array{0: User, 1: Entity}
     */
    protected function studentRequestFixture(): array
    {
        return ['scouting-requests', ScoutingRequest::class, $this->scoutingPayload()];
    }

    protected function createSubmissionForDeliveryTest(): array
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);
        Storage::fake('local');
        [$user] = $this->createApplicantContext();
        $this->actingAs($user)->post(route('scouting-requests.store'), $this->scoutingPayload())->assertRedirect()->assertSessionHasNoErrors();
        $record = ScoutingRequest::query()->firstOrFail();

        return [$user, $record, route('scouting-requests.submit', $record), route('scouting-requests.show', $record)];
    }

    private function createApplicantContext(array $userOverrides = [], array $entityOverrides = []): array
    {
        $group = Group::query()->where('code', 'organizations')->firstOrFail();

        $entity = Entity::query()->create($entityOverrides + [
            'group_id' => $group->getKey(),
            'code' => 'applicant-studio',
            'name_en' => 'Applicant Studio',
            'name_ar' => 'Applicant Studio',
            'registration_no' => 'ORG-100',
            'registration_type' => 'company',
            'status' => 'active',
            'email' => 'studio@example.com',
            'phone' => '065555555',
        ]);

        $user = User::query()->create($userOverrides + [
            'name' => 'Applicant User',
            'username' => 'applicant-user',
            'email' => 'applicant-user@example.com',
            'national_id' => '1000000000',
            'phone' => '0790000000',
            'registration_type' => 'company',
            'status' => 'active',
            'password' => Hash::make('Password@123'),
        ]);

        $user->entities()->attach($entity, [
            'job_title' => 'Producer',
            'is_primary' => true,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($entity->getKey());

        try {
            $user->assignRole('applicant_owner');
        } finally {
            $registrar->setPermissionsTeamId(null);
        }

        return [$user, $entity];
    }

    /**
     * @return array<string, mixed>
     */
    private function scoutingPayload(array $overrides = []): array
    {
        $payload = [
            'project_name' => 'Border Light',
            'project_nationality' => 'jordanian',
            'producer_name' => 'Local Producer',
            'producer_nationality' => 'jordanian',
            'production_company_name' => 'Applicant Studio',
            'producer_phone' => '065555555',
            'producer_mobile' => '0799999999',
            'producer_fax' => '065555556',
            'producer_email' => 'producer@example.com',
            'producer_profile_url' => 'https://example.com/producer',
            'contact_address' => 'Amman',
            'website_url' => 'https://example.com',
            'liaison_name' => 'Liaison Name',
            'liaison_job_title' => 'Coordinator',
            'liaison_email' => 'liaison@example.com',
            'liaison_mobile' => '0799999999',
            'production_types' => ['documentary'],
            'production_type_other' => null,
            'scout_start_date' => '2026-05-01',
            'scout_end_date' => '2026-05-05',
            'production_start_date' => '2026-06-01',
            'production_end_date' => '2026-06-10',
            'project_summary' => 'A scouting mission across multiple locations in Jordan.',
            'story_text' => 'A brief documentary concept.',
            'story_file' => $this->fakePdf('story.pdf', 120),
            'locations' => [
                [
                    'governorate' => 'amman',
                    'location_name' => 'Amman Citadel',
                    'google_map_url' => 'https://maps.google.com/citadel',
                    'location_type' => 'archaeological_sites',
                    'location_description' => 'Historic hilltop ruins.',
                    'start_date' => '2026-05-01',
                    'end_date' => '2026-05-02',
                ],
            ],
            'crew' => [
                [
                    'name' => 'Crew Member',
                    'job_title' => 'Researcher',
                    'nationality' => 'jordanian',
                    'national_id_passport' => '1234567890',
                ],
            ],
        ];

        return array_merge($payload, $overrides);
    }
}
