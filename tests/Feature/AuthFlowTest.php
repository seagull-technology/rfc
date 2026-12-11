<?php

namespace Tests\Feature;

use App\Models\Entity;
use App\Models\Group;
use App\Models\User;
use App\Notifications\RegistrationCompletionRequestedNotification;
use App\Notifications\RegistrationSubmittedNotification;
use App\Services\OtpService;
use App\Services\SmsService;
use App\Services\StudentRegistrationLookupService;
use Database\Seeders\AccessControlSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ViewErrorBag;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AuthFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_access_control_reseeding_does_not_reset_existing_system_account_passwords(): void
    {
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $rfcOwner = User::query()->where('email', 'ref@ref.test')->firstOrFail();
        $admin->forceFill(['password' => Hash::make('ExistingAdminPassword!1')])->save();
        $rfcOwner->forceFill(['password' => Hash::make('ExistingRfcPassword!1')])->save();

        $this->seed(AccessControlSeeder::class);

        $this->assertTrue(Hash::check('ExistingAdminPassword!1', $admin->fresh()->password));
        $this->assertTrue(Hash::check('ExistingRfcPassword!1', $rfcOwner->fresh()->password));
    }

    public function test_student_registration_creates_user_entity_and_scoped_role(): void
    {
        $this->seed(AccessControlSeeder::class);

        $lookupResponse = $this->post(route('register.student.lookup'), [
            'national_id' => '9876543210',
            'birth_date' => '1999-01-15',
        ]);

        $lookupResponse->assertOk();
        $studentData = $lookupResponse->json('data');

        $response = $this->post(route('register.store'), [
            'registration_type' => 'student',
            'email' => 'ali@example.com',
            'national_id' => '9876543210',
            'birth_date' => '1999-01-15',
            'phone' => '0791234567',
            'address' => 'Student address, Amman',
            'student_lookup_verified' => '1',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]);

        $response
            ->assertRedirect(route('register.submitted'));

        $user = User::query()->where('email', 'ali@example.com')->firstOrFail();
        $entity = Entity::query()->where('national_id', '9876543210')->firstOrFail();

        $this->assertSame('student', $user->registration_type);
        $this->assertSame('student', $entity->registration_type);
        $this->assertDatabaseHas('notifications', ['type' => RegistrationSubmittedNotification::class]);
        $this->assertSame('pending_review', $user->status);
        $this->assertSame('pending_review', $entity->status);
        $this->assertSame($studentData['full_name'], $user->name);
        $this->assertSame($studentData['full_name'], $entity->name_en);
        $this->assertSame($studentData['birth_date'], data_get($entity->metadata, 'birth_date'));
        $this->assertSame($studentData['gender'], data_get($entity->metadata, 'gender'));
        $this->assertSame($studentData['nationality'], data_get($entity->metadata, 'nationality'));
        $this->assertSame($studentData['university_name'], data_get($entity->metadata, 'university_name'));
        $this->assertSame($studentData['major'], data_get($entity->metadata, 'major'));
        $this->assertSame('Student address, Amman', data_get($entity->metadata, 'address'));

        $this->assertDatabaseHas('entity_user', [
            'entity_id' => $entity->getKey(),
            'user_id' => $user->getKey(),
            'is_primary' => 1,
        ]);

        app(PermissionRegistrar::class)->setPermissionsTeamId($entity->getKey());
        $this->assertTrue($user->hasRole('applicant_owner'));
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);
    }

    public function test_student_registration_requires_verified_national_id_lookup(): void
    {
        $this->seed(AccessControlSeeder::class);

        $response = $this->from(route('register'))->post(route('register.store'), [
            'registration_type' => 'student',
            'email' => 'unchecked@example.com',
            'national_id' => '9876543211',
            'birth_date' => '1999-01-16',
            'phone' => '0791234568',
            'address' => 'Unchecked student address',
            'student_lookup_verified' => '1',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]);

        $response
            ->assertRedirect(route('register'))
            ->assertSessionHasErrors('national_id');

        $this->assertDatabaseMissing('users', [
            'email' => 'unchecked@example.com',
        ]);
    }

    public function test_duplicate_registration_receives_the_same_neutral_acknowledgement(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        User::factory()->create([
            'email' => 'existing-registration@example.com',
            'phone' => '962799999991',
        ]);

        $this->post(route('register.student.lookup'), [
            'national_id' => '9876543290',
            'birth_date' => '1999-01-15',
        ])->assertOk();

        $response = $this->from(route('register'))->post(route('register.store'), [
            'registration_type' => 'student',
            'email' => 'existing-registration@example.com',
            'national_id' => '9876543290',
            'birth_date' => '1999-01-15',
            'phone' => '0799999992',
            'address' => 'Registration enumeration test',
            'student_lookup_verified' => '1',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]);

        $response
            ->assertRedirect(route('register.submitted'))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('users', ['national_id' => '9876543290']);
        $this->assertNull(session(StudentRegistrationLookupService::SESSION_KEY));
    }

    public function test_existing_verified_identifier_does_not_change_the_public_lookup_response(): void
    {
        $this->seed(AccessControlSeeder::class);
        $group = Group::query()->where('code', 'individuals')->firstOrFail();

        User::factory()->create(['national_id' => '9876543291']);
        Entity::query()->create([
            'group_id' => $group->getKey(),
            'name_en' => 'Existing Student',
            'name_ar' => 'Existing Student',
            'national_id' => '9876543291',
            'registration_type' => 'student',
            'status' => 'active',
        ]);

        $this->post(route('register.student.lookup'), [
            'national_id' => '9876543291',
            'birth_date' => '1999-01-15',
        ])->assertOk()
            ->assertJsonPath('message', 'National ID and date of birth verified; student details were filled.');
    }

    public function test_registration_submitted_page_shows_durable_confirmation(): void
    {
        $this->refreshApplicationWithLocale('en');

        $this->get(route('register.submitted'))
            ->assertOk()
            ->assertSeeText('Thank you for your registration request')
            ->assertSeeText('If the details are eligible for a new registration')
            ->assertSeeText('Go to sign in');
    }

    public function test_student_lookup_uses_mohe_undergraduate_last_semester_when_gsb_is_configured(): void
    {
        $this->seed(AccessControlSeeder::class);

        Cache::forget('gsb:mohe_undergraduate:last_semester:9876543213:1998-10-03');

        config()->set('services.gsb.enabled', true);
        config()->set('services.gsb.client_id', 'client-id');
        config()->set('services.gsb.client_secret', 'client-secret');
        config()->set('services.gsb.services.mohe_undergraduate_students.enabled', true);
        config()->set('services.gsb.services.mohe_undergraduate_students.base_url', 'https://api-gateway.stg.gsb.gov.jo:9443');
        config()->set('services.gsb.services.mohe_undergraduate_students.path', '/porg-g2g/g2g/api/LastSemester');

        Http::fake([
            'https://api-gateway.stg.gsb.gov.jo:9443/porg-g2g/g2g/api/LastSemester' => Http::response([
                'code' => 200,
                'message' => 'Success',
                'data' => [
                    [
                        'STUDENT_NAME' => 'سجل تخرج سابق',
                        'BIRTH_DATE' => '03-OCT-98',
                        'INSTITUTE_NAME' => 'جامعة سابقة',
                        'major' => 'تخصص سابق',
                        'STATUS_CODE' => '7',
                        'student_status' => 'خريج',
                    ],
                    [
                        'STUDENT_NAME' => 'طالب جامعي تجريبي',
                        'BIRTH_DATE' => '03-OCT-98',
                        'gender_desc' => 'ذكر',
                        'NATIONALITY' => 'أردني',
                        'INSTITUTE_NAME' => 'جامعة تجريبية',
                        'major' => 'ذكاء الاعمال',
                        'S_MAJOR_NAME' => 'اقتصاد',
                        'degree' => 'البكالوريوس',
                        'STATUS_CODE' => '1',
                        'student_status' => 'منتظم',
                        'STUDENT_PHONE' => '799999999',
                        'STUDENT_ID' => 'TEST-2018-001',
                        'UNIVERSITY_TYPE_NAME' => 'خاصة',
                        'INSTITUTE_GOVERNORATE' => 'محافظة العاصمة',
                        'CITY_NAME' => 'عمان',
                    ],
                ],
            ], 200),
        ]);

        $response = $this->post(route('register.student.lookup'), [
            'national_id' => '9876543213',
            'birth_date' => '03/10/1998',
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('data.full_name', 'طالب جامعي تجريبي')
            ->assertJsonPath('data.birth_date', '1998-10-03')
            ->assertJsonPath('data.gender', 'male')
            ->assertJsonPath('data.nationality', 'أردني')
            ->assertJsonPath('data.university_name', 'جامعة تجريبية')
            ->assertJsonPath('data.major', 'ذكاء الاعمال')
            ->assertJsonPath('data.student_phone', '0799999999')
            ->assertJsonPath('data.student_id', 'TEST-2018-001');

        Http::assertSent(fn ($request): bool => $request->url() === 'https://api-gateway.stg.gsb.gov.jo:9443/porg-g2g/g2g/api/LastSemester'
            && $request['nationalNo'] === '9876543213'
            && $request['birthDate'] === '1998-10-03');
    }

    public function test_student_lookup_continues_to_mohe_when_optional_cspd_data_is_unavailable(): void
    {
        $this->seed(AccessControlSeeder::class);

        $nationalId = '2000738558';
        $birthDate = '2003-09-18';

        Cache::forget('gsb:cspd_personal_info_masked:'.hash('sha256', $nationalId));
        Cache::forget("gsb:mohe_undergraduate:last_semester:{$nationalId}:{$birthDate}");

        config()->set('services.gsb.enabled', true);
        config()->set('services.gsb.client_id', 'client-id');
        config()->set('services.gsb.client_secret', 'client-secret');
        config()->set('services.gsb.services.cspd_personal_info_masked.enabled', true);
        config()->set('services.gsb.services.cspd_personal_info_masked.base_url', 'https://api-gateway.stg.gsb.gov.jo:9443');
        config()->set('services.gsb.services.cspd_personal_info_masked.path', '/porg-g2g/g2g/masked/api/person-info');
        config()->set('services.gsb.services.cspd_personal_info_masked.method', 'GET');
        config()->set('services.gsb.services.mohe_undergraduate_students.enabled', true);
        config()->set('services.gsb.services.mohe_undergraduate_students.base_url', 'https://api-gateway.stg.gsb.gov.jo:9443');
        config()->set('services.gsb.services.mohe_undergraduate_students.path', '/porg-g2g/g2g/api/LastSemester');

        Http::fake([
            'https://api-gateway.stg.gsb.gov.jo:9443/porg-g2g/g2g/masked/api/person-info*' => Http::response([
                'code' => 200,
                'message' => 'Success',
                'data' => [],
            ], 200),
            'https://api-gateway.stg.gsb.gov.jo:9443/porg-g2g/g2g/api/LastSemester' => Http::response([
                'code' => 200,
                'message' => 'Success',
                'data' => [[
                    'STUDENT_NAME' => 'طالب جامعي تجريبي',
                    'BIRTH_DATE' => '18-SEP-03',
                    'gender_desc' => 'ذكر',
                    'NATIONALITY' => 'أردني',
                    'INSTITUTE_NAME' => 'جامعة الزيتونة الأردنية الخاصة',
                    'major' => 'ذكاء الاعمال',
                    'STATUS_CODE' => '1',
                    'student_status' => 'منتظم',
                ]],
            ], 200),
        ]);

        $response = $this->post(route('register.student.lookup'), [
            'national_id' => $nationalId,
            'birth_date' => '18/09/2003',
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('data.full_name', 'طالب جامعي تجريبي')
            ->assertJsonPath('data.birth_date', $birthDate)
            ->assertJsonPath('data.university_name', 'جامعة الزيتونة الأردنية الخاصة')
            ->assertJsonPath('data.major', 'ذكاء الاعمال');

        Http::assertSentCount(2);
        Http::assertSent(fn ($request): bool => str_starts_with(
            $request->url(),
            'https://api-gateway.stg.gsb.gov.jo:9443/porg-g2g/g2g/masked/api/person-info',
        ));
        Http::assertSent(fn ($request): bool => $request->url() === 'https://api-gateway.stg.gsb.gov.jo:9443/porg-g2g/g2g/api/LastSemester'
            && $request['nationalNo'] === $nationalId
            && $request['birthDate'] === $birthDate);
    }

    public function test_student_lookup_uses_a_generic_response_for_graduate_record(): void
    {
        $this->seed(AccessControlSeeder::class);

        Cache::forget('gsb:mohe_undergraduate:last_semester:9876543214:1998-10-03');

        config()->set('services.gsb.enabled', true);
        config()->set('services.gsb.client_id', 'client-id');
        config()->set('services.gsb.client_secret', 'client-secret');
        config()->set('services.gsb.services.mohe_undergraduate_students.enabled', true);
        config()->set('services.gsb.services.mohe_undergraduate_students.base_url', 'https://api-gateway.stg.gsb.gov.jo:9443');
        config()->set('services.gsb.services.mohe_undergraduate_students.path', '/porg-g2g/g2g/api/LastSemester');

        Http::fake([
            'https://api-gateway.stg.gsb.gov.jo:9443/porg-g2g/g2g/api/LastSemester' => Http::response([
                'code' => 200,
                'message' => 'Success',
                'data' => [[
                    'STUDENT_NAME' => 'خريج جامعي تجريبي',
                    'BIRTH_DATE' => '03-OCT-98',
                    'INSTITUTE_NAME' => 'جامعة تجريبية',
                    'major' => 'هندسة البرمجيات',
                    'STATUS_CODE' => '7',
                    'student_status' => 'خريج',
                ]],
            ], 200),
        ]);

        $response = $this->post(route('register.student.lookup'), [
            'national_id' => '9876543214',
            'birth_date' => '03/10/1998',
        ]);

        $response
            ->assertUnprocessable()
            ->assertJsonPath('error', 'LOOKUP_FAILED')
            ->assertJsonPath('message', 'We could not verify this national ID and date of birth right now.');

        $this->assertNull(session(StudentRegistrationLookupService::SESSION_KEY));

        Http::assertSent(fn ($request): bool => $request['birthDate'] === '1998-10-03');
    }

    public function test_student_lookup_uses_the_same_generic_response_when_no_student_matches(): void
    {
        $this->seed(AccessControlSeeder::class);

        Cache::forget('gsb:mohe_undergraduate:last_semester:9876543215:1998-10-03');

        config()->set('services.gsb.enabled', true);
        config()->set('services.gsb.client_id', 'client-id');
        config()->set('services.gsb.client_secret', 'client-secret');
        config()->set('services.gsb.services.mohe_undergraduate_students.enabled', true);
        config()->set('services.gsb.services.mohe_undergraduate_students.base_url', 'https://api-gateway.stg.gsb.gov.jo:9443');
        config()->set('services.gsb.services.mohe_undergraduate_students.path', '/porg-g2g/g2g/api/LastSemester');

        Http::fake([
            'https://api-gateway.stg.gsb.gov.jo:9443/porg-g2g/g2g/api/LastSemester' => Http::response([
                'code' => 404,
                'message' => 'No data found',
                'data' => [],
            ], 404),
        ]);

        $response = $this->post(route('register.student.lookup'), [
            'national_id' => '9876543215',
            'birth_date' => '03/10/1998',
        ]);

        $response
            ->assertUnprocessable()
            ->assertJsonPath('error', 'LOOKUP_FAILED')
            ->assertJsonPath('message', 'We could not verify this national ID and date of birth right now.');

        $this->assertNull(session(StudentRegistrationLookupService::SESSION_KEY));
    }

    public function test_pending_student_user_cannot_sign_in_before_admin_approval(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $this->post(route('register.student.lookup'), [
            'national_id' => '9876543212',
            'birth_date' => '1999-01-17',
        ])->assertOk();

        $this->post(route('register.store'), [
            'registration_type' => 'student',
            'email' => 'pending-student@example.com',
            'national_id' => '9876543212',
            'birth_date' => '1999-01-17',
            'phone' => '0791234569',
            'address' => 'Pending student address',
            'student_lookup_verified' => '1',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ])->assertRedirect(route('register.submitted'));

        $response = $this->from(route('login'))->post(route('login.store'), [
            'identifier' => 'pending-student@example.com',
            'password' => 'Password123!',
        ]);

        $response
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors([
                'identifier' => 'The provided login credentials are invalid.',
            ]);

        $this->assertGuest();
    }

    public function test_verified_nameless_establishment_requires_a_real_name_and_remains_pending(): void
    {
        Storage::fake('local');
        $this->seed(AccessControlSeeder::class);
        $this->withSession(['company_registration_lookup' => [
            'ok' => true, 'registration_number' => '100000001', 'lookup_registration_date' => '2024-06-02',
            'data' => ['entity_name' => null, 'company_registration_date' => '2024-06-02', 'company_capital' => '500'],
            'meta' => ['source' => 'gsb_mit_services', 'name_requires_review' => true],
        ]]);
        $fields = [
            'registration_type' => 'company', 'registration_number' => '100000001',
            'company_lookup_registration_date' => '2024-06-02', 'company_lookup_verified' => '1',
            'email' => 'info@futurefilms.test', 'phone' => '0790000001', 'address' => 'Amman',
            'description' => '', 'company_capital' => '999', 'registration_document' => $this->fakePdf('license.pdf', 250),
            'password' => 'Password123!', 'password_confirmation' => 'Password123!',
        ];
        $this->post(route('register.store'), $fields + ['entity_name' => '_'])->assertSessionHasErrors('entity_name');
        $this->post(route('register.store'), $fields + ['entity_name' => 'مؤسسة الإنتاج'])
            ->assertRedirect(route('register.submitted'));
        $entity = Entity::where('registration_no', '100000001')->firstOrFail();
        $this->assertSame('pending_review', $entity->status);
        $this->assertSame('مؤسسة الإنتاج', $entity->name_ar);
        $this->assertSame('applicant', $entity->metadata['company_name_source']);
        $this->assertSame('500', $entity->metadata['company_capital']);
    }

    public function test_company_registration_creates_entity_account_and_stores_uploaded_document(): void
    {
        Storage::fake('local');
        $this->seed(AccessControlSeeder::class);

        $lookupResponse = $this->post(route('register.company.lookup'), [
            'registration_number' => '2000011122',
        ]);

        $lookupResponse->assertOk();
        $companyData = $lookupResponse->json('data');

        $response = $this->post(route('register.store'), [
            'registration_type' => 'company',
            'registration_number' => '2000011122',
            'email' => 'info@futurefilms.test',
            'phone' => '0790000001',
            'address' => 'Amman, Jordan',
            'description' => 'Production house',
            'registration_document' => $this->fakePdf('license.pdf', 250),
            'logo' => UploadedFile::fake()->image('company-logo.png')->size(100),
            'company_lookup_verified' => '1',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]);

        $response
            ->assertRedirect(route('register.submitted'));

        $entity = Entity::query()->where('registration_no', '2000011122')->firstOrFail();
        $user = User::query()->where('email', 'info@futurefilms.test')->firstOrFail();

        $this->assertSame('company', $entity->registration_type);
        $this->assertSame('company', $user->registration_type);
        $this->assertDatabaseHas('notifications', ['type' => RegistrationSubmittedNotification::class]);
        $this->assertSame('pending_review', $entity->status);
        $this->assertSame('pending_review', $user->status);
        $this->assertSame($companyData['entity_name'], $entity->name_en);
        $this->assertSame($companyData['company_registration_date'], data_get($entity->metadata, 'company_registration_date'));
        $this->assertSame($companyData['company_capital'], data_get($entity->metadata, 'company_capital'));
        $this->assertSame('Amman, Jordan', data_get($entity->metadata, 'address'));
        $this->assertSame('Production house', data_get($entity->metadata, 'description'));
        Storage::disk('local')->assertExists((string) data_get($entity->metadata, 'registration_document_path'));
        Storage::disk('local')->assertExists((string) data_get($entity->metadata, 'logo_path'));
        $this->assertSame('company-logo.png', data_get($entity->metadata, 'logo_name'));
        $this->assertSame('image/png', data_get($entity->metadata, 'logo_mime'));
    }

    public function test_registration_page_exposes_registration_address_fields(): void
    {
        $this->refreshApplicationWithLocale('en');

        $response = $this->get(route('register'));

        $response
            ->assertOk()
            ->assertSeeText('Student address')
            ->assertSee('id="student-address"', false)
            ->assertSee('data-student-birth-date', false)
            ->assertSee('data-student-birth-date-open', false)
            ->assertSeeText('These details were retrieved from the government record and are locked for editing.')
            ->assertSee('data-student-lookup-field="full_name" disabled', false)
            ->assertSeeText('Company address')
            ->assertSee('id="company-address"', false)
            ->assertSee('data-company-lookup-field="entity_name" disabled', false)
            ->assertSee('autocomplete="street-address"', false);

        $content = $response->getContent();

        $this->assertStringContainsString('const initializePicker = function () {', $content);
        $this->assertStringContainsString("window.addEventListener('load', initializePicker, { once: true });", $content);
        $this->assertStringContainsString('const picker = initializePicker();', $content);
        $this->assertStringContainsString("input.addEventListener('pointerdown', initializePicker);", $content);
        $this->assertStringContainsString('js/flatpickr.min.js', $content);
        $this->assertStringContainsString('css/flatpickr.min.css', $content);
    }

    public function test_registration_page_uses_native_submission_and_preserves_optional_logo_fields(): void
    {
        $this->refreshApplicationWithLocale('en');

        $content = $this->get(route('register'))->assertOk()->getContent();

        $this->assertSame(4, substr_count($content, 'data-submit-timeout-ms="30000"'));
        $this->assertSame(4, substr_count($content, 'tabindex="-1" data-registration-submit-timeout'));
        $this->assertStringContainsString('data-student-account-required', $content);
        $this->assertStringContainsString('data-company-account-required', $content);
        $this->assertStringContainsString(
            "input.required = isRequired && input.hasAttribute('data-student-account-required');",
            $content,
        );
        $this->assertStringContainsString(
            "input.required = isRequired && input.hasAttribute('data-company-account-required');",
            $content,
        );
        $this->assertSame(4, preg_match_all('/<input[^>]+name="logo"[^>]*>/', $content, $logoInputs));

        foreach ($logoInputs[0] as $logoInput) {
            $this->assertStringNotContainsString('account-required', $logoInput);
        }

        $this->assertStringNotContainsString('form.requestSubmit(submitButton)', $content);
        $this->assertStringNotContainsString("submitButton.addEventListener('click'", $content);
        $this->assertStringContainsString("form.addEventListener('rfc:submit-timeout'", $content);

        $submitStateScript = file_get_contents(public_path('js/form-submit-state.js'));

        $this->assertIsString($submitStateScript);
        $this->assertStringContainsString('form.dataset.submitTimeoutMs', $submitStateScript);
        $this->assertStringContainsString("new CustomEvent('rfc:submit-timeout'", $submitStateScript);
        $this->assertStringContainsString('window.clearTimeout(state.timeoutId)', $submitStateScript);
    }

    public function test_registration_validation_audit_logs_only_safe_field_metadata(): void
    {
        $email = 'private-registration@example.com';
        $phone = '0797777777';

        Log::spy();

        $this->from(route('register'))->post(route('register.store'), [
            'registration_type' => 'company',
            'email' => $email,
            'phone' => $phone,
        ])->assertRedirect(route('register'))
            ->assertSessionHasErrors([
                'registration_number',
                'address',
                'registration_document',
                'company_lookup_verified',
                'password',
            ]);

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(function (string $message, array $context) use ($email, $phone): bool {
                $encodedContext = json_encode($context);

                return $message === 'Registration validation rejected'
                    && ($context['route'] ?? null) === 'register.store'
                    && ($context['registration_type'] ?? null) === 'company'
                    && in_array('registration_document', $context['fields'] ?? [], true)
                    && is_string($encodedContext)
                    && ! str_contains($encodedContext, $email)
                    && ! str_contains($encodedContext, $phone);
            });
    }

    public function test_registration_upload_rejection_is_audited_without_file_details(): void
    {
        $fileName = 'private-company-document.pdf';
        $activePdf = UploadedFile::fake()->createWithContent(
            $fileName,
            "%PDF-1.7\n1 0 obj\n<< /OpenAction 2 0 R /JavaScript true >>\nendobj\n%%EOF",
        );

        Log::spy();

        $response = $this->post(route('register.store'), [
            'registration_type' => 'company',
            'registration_document' => $activePdf,
        ]);

        $response
            ->assertRedirect(route('register'))
            ->assertSessionHasErrors([
                'registration_document' => 'The document contains active or embedded content. Upload a flattened/printed PDF or a JPG/PNG scan instead.',
            ]);

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(function (string $message, array $context) use ($fileName): bool {
                $encodedContext = json_encode($context);

                return $message === 'Registration validation rejected'
                    && ($context['route'] ?? null) === 'register.store'
                    && ($context['stage'] ?? null) === 'upload_inspection'
                    && ($context['fields'] ?? null) === ['registration_document']
                    && ($context['reason'] ?? null) === 'active_content'
                    && is_string($encodedContext)
                    && ! str_contains($encodedContext, $fileName);
            });
    }

    public function test_arabic_registration_upload_rejection_returns_to_the_form_without_a_referer(): void
    {
        $this->refreshApplicationWithLocale('ar');

        $activePdf = UploadedFile::fake()->createWithContent(
            'active-company-document.pdf',
            "%PDF-1.7\n1 0 obj\n<< /OpenAction 2 0 R /JavaScript true >>\nendobj\n%%EOF",
        );

        $this->post(route('register.store'), [
            'registration_type' => 'company',
            'registration_document' => $activePdf,
        ])->assertRedirect(route('register'))
            ->assertSessionHas('_old_input.registration_type', 'company')
            ->assertSessionHasErrors([
                'registration_document' => 'يحتوي المستند على محتوى نشط أو مضمّن. يرجى رفع نسخة PDF مسطحة/مطبوعة أو صورة ممسوحة بصيغة JPG أو PNG.',
            ]);
    }

    public function test_company_registration_page_accepts_one_to_ten_digit_national_ids(): void
    {
        $this->refreshApplicationWithLocale('en');

        $response = $this->get(route('register'));

        $response->assertOk();

        $content = $response->getContent();
        $companyLookupScript = strstr($content, 'const setupCompanyLookup = function () {');

        $this->assertStringContainsString('pattern="\\d{1,10}"', $content);
        $this->assertIsString($companyLookupScript);
        $this->assertStringContainsString('if (!/^\\d{1,10}$/.test(value))', $companyLookupScript);
        $this->assertStringNotContainsString('if (!/^\\d{10}$/.test(value))', $companyLookupScript);
    }

    public function test_company_registration_requires_verified_commercial_registration_lookup(): void
    {
        Storage::fake('local');
        $this->seed(AccessControlSeeder::class);

        $response = $this->from(route('register'))->post(route('register.store'), [
            'registration_type' => 'company',
            'registration_number' => '2000033344',
            'email' => 'unchecked-company@example.com',
            'phone' => '0790000002',
            'address' => 'Amman, Jordan',
            'description' => 'Production house',
            'registration_document' => $this->fakePdf('license.pdf', 250),
            'company_lookup_verified' => '1',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]);

        $response
            ->assertRedirect(route('register'))
            ->assertSessionHasErrors('registration_number');

        $this->assertDatabaseMissing('users', [
            'email' => 'unchecked-company@example.com',
        ]);
    }

    public function test_company_lookup_uses_ccd_company_registry_when_record_exists(): void
    {
        Cache::forget('gsb:ccd_company:44455');

        $this->configureCompanyGsbServices();

        Http::fake([
            'https://api-gateway.stg.gsb.gov.jo:9443/porg-g2g/g2g/api/companies/CompanybyNo/44455' => Http::response([
                'success' => 200,
                'message' => 'Success',
                'data' => [
                    'companame' => 'النورس للحلول التكنولوجية',
                    'regdate' => '2008-08-13T00:00:00',
                    'totalcapital' => 10000,
                    'typearabicname' => 'ذات مسؤولية محدودة',
                    'governatE_DESC' => ' عمان',
                    'regno' => 16985,
                    'compstat' => 'قائمة',
                    'compstatus' => 1,
                ],
            ]),
        ]);

        $response = $this->post(route('register.company.lookup'), [
            'registration_number' => '44455',
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('data.entity_name', 'النورس للحلول التكنولوجية')
            ->assertJsonPath('data.company_registration_date', '2008-08-13')
            ->assertJsonPath('data.company_capital', '10000')
            ->assertJsonPath('data.organization_type', 'ذات مسؤولية محدودة')
            ->assertJsonPath('data.governorate', 'عمان')
            ->assertJsonPath('data.commercial_registration_number', '16985')
            ->assertJsonPath('data.registry_status', 'قائمة')
            ->assertJsonPath('meta.source', 'gsb_ccd_company');

        Http::assertSent(fn ($request): bool => $request->method() === 'GET'
            && $request->url() === 'https://api-gateway.stg.gsb.gov.jo:9443/porg-g2g/g2g/api/companies/CompanybyNo/44455'
            && $request->hasHeader('X-MODEE-Client-Id', 'client-id'));
    }

    public function test_company_lookup_falls_back_to_mit_for_establishment_record(): void
    {
        Cache::forget('gsb:ccd_company:66677');
        Cache::forget('gsb:mit_individual_registry:66677');

        $this->configureCompanyGsbServices();

        Http::fake([
            'https://api-gateway.stg.gsb.gov.jo:9443/porg-g2g/g2g/api/companies/CompanybyNo/66677' => Http::response(['data' => []]),
            'https://api-gateway.stg.gsb.gov.jo:9443/porg-g2g/g2g/api/Registry/getIndividualRegistry*' => Http::response([
                'status' => 200,
                'message' => 'Success',
                'data' => [
                    'intID_Number' => 66677,
                    'decCapitalValue' => 5000,
                    'decRegistryNo' => '567036',
                    'strGovernorateName' => 'عمان',
                    'strRegistryAddress' => '_',
                    'strRegistryName' => 'مؤسسة نطاق التميز للحلول البرمجية والتسويقية',
                    'intRegistryStatusCode' => 1,
                    'dtmRegistryDate' => '02/06/2024',
                    'strRegistryStatus' => 'قائمه',
                    'hasData' => true,
                ],
            ]),
        ]);

        $response = $this->post(route('register.company.lookup'), [
            'registration_number' => '66677',
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('data.entity_name', 'مؤسسة نطاق التميز للحلول البرمجية والتسويقية')
            ->assertJsonPath('data.company_registration_date', '2024-06-02')
            ->assertJsonPath('data.company_capital', '5000')
            ->assertJsonPath('data.organization_type', 'مؤسسة فردية')
            ->assertJsonPath('data.governorate', 'عمان')
            ->assertJsonPath('data.commercial_registration_number', '567036')
            ->assertJsonPath('data.registry_status', 'قائمه')
            ->assertJsonPath('meta.source', 'gsb_mit_services')
            ->assertJsonCount(2, 'meta.attempts');

        Http::assertSent(fn ($request): bool => $request->method() === 'GET'
            && str_starts_with($request->url(), 'https://api-gateway.stg.gsb.gov.jo:9443/porg-g2g/g2g/api/Registry/getIndividualRegistry?')
            && $request['nationalNo'] === '66677');
    }

    public function test_company_lookup_uses_a_generic_response_for_unknown_national_number(): void
    {
        Cache::forget('gsb:ccd_company:99999');
        Cache::forget('gsb:mit_individual_registry:99999');

        $this->configureCompanyGsbServices();

        Http::fake([
            'https://api-gateway.stg.gsb.gov.jo:9443/porg-g2g/g2g/api/companies/CompanybyNo/99999' => Http::response([], 404),
            'https://api-gateway.stg.gsb.gov.jo:9443/porg-g2g/g2g/api/Registry/getIndividualRegistry*' => Http::response([], 404),
        ]);

        $this->postJson(route('register.company.lookup'), [
            'registration_number' => '99999',
        ])->assertUnprocessable()
            ->assertJsonPath('error', 'LOOKUP_FAILED')
            ->assertJsonPath(
                'message',
                'We could not verify this establishment national number right now.',
            );
    }

    public function test_company_lookup_rejects_non_numeric_or_more_than_ten_digit_numbers(): void
    {
        $this->postJson(route('register.company.lookup'), [
            'registration_number' => 'COMP-123',
        ])->assertUnprocessable()->assertJsonValidationErrors('registration_number');

        $this->postJson(route('register.company.lookup'), [
            'registration_number' => '12345678901',
        ])->assertUnprocessable()->assertJsonValidationErrors('registration_number');
    }

    public function test_ngo_registration_creates_pending_account_with_address(): void
    {
        $this->assertOrganizationRegistrationCreatesPendingAccount(
            registrationType: 'ngo',
            registrationNumber: 'NGO-REG-1122',
            email: 'ngo-registration@example.com',
            phone: '0790000011',
            address: 'NGO address, Amman',
        );
    }

    public function test_school_registration_creates_pending_account_with_address(): void
    {
        $this->assertOrganizationRegistrationCreatesPendingAccount(
            registrationType: 'school',
            registrationNumber: 'SCH-REG-1122',
            email: 'school-registration@example.com',
            phone: '0790000012',
            address: 'School address, Amman',
        );
    }

    public function test_pending_organization_user_can_sign_in_and_is_sent_to_registration_status_page(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);
        Mail::fake();

        $group = Group::query()->where('code', 'organizations')->firstOrFail();
        $reviewer = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();

        $user = User::query()->create([
            'name' => 'Pending Org',
            'username' => 'pending-org',
            'email' => 'pending@example.com',
            'phone' => '0793000000',
            'status' => 'pending_review',
            'registration_type' => 'company',
            'password' => Hash::make('password123'),
        ]);

        $entity = Entity::query()->create([
            'group_id' => $group->getKey(),
            'name_en' => 'Pending Org',
            'name_ar' => 'Pending Org',
            'registration_no' => 'PEND-001',
            'email' => 'pending@example.com',
            'phone' => '0793000000',
            'status' => 'pending_review',
            'registration_type' => 'company',
            'metadata' => [
                'address' => 'Amman',
                'review' => [
                    'decision' => 'needs_completion',
                    'note' => 'Please update the trade license copy.',
                    'reviewed_at' => '2026-04-12 10:00:00',
                    'reviewed_by_user_id' => $reviewer->getKey(),
                ],
                'review_history' => [
                    [
                        'decision' => 'approve',
                        'note' => 'Initial registration accepted.',
                        'reviewed_at' => '2026-04-10 09:00:00',
                        'reviewed_by_user_id' => $reviewer->getKey(),
                    ],
                    [
                        'decision' => 'needs_completion',
                        'note' => 'Please update the trade license copy.',
                        'reviewed_at' => '2026-04-12 10:00:00',
                        'reviewed_by_user_id' => $reviewer->getKey(),
                    ],
                ],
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
        $user->notify(new RegistrationCompletionRequestedNotification(
            entity: $entity,
            decision: 'needs_completion',
            note: 'Please update the trade license copy.',
        ));

        $loginResponse = $this->post(route('login.store'), [
            'identifier' => 'PEND-001',
            'password' => 'password123',
        ]);

        $loginResponse->assertRedirect(route('otp.create'));

        $verifyResponse = $this->post(route('otp.store'), [
            'code' => (string) session('otp_debug_code'),
        ]);

        $verifyResponse->assertRedirect(route('dashboard'));

        $dashboardResponse = $this->actingAs($user)->get('/en/dashboard');

        $dashboardResponse
            ->assertOk()
            ->assertSeeText('Registration Status')
            ->assertSeeText('Latest registration update')
            ->assertSeeText('Registration review history')
            ->assertSeeText('Please update the trade license copy.')
            ->assertSeeText('Registration update required')
            ->assertSeeText('Approve registration');
    }

    public function test_pending_school_user_cannot_sign_in_before_admin_approval(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $group = Group::query()->where('code', 'organizations')->firstOrFail();

        $user = User::query()->create([
            'name' => 'Pending School',
            'username' => 'pending-school',
            'email' => 'school@example.com',
            'phone' => '0793111111',
            'status' => 'pending_review',
            'registration_type' => 'school',
            'password' => Hash::make('password123'),
        ]);

        $entity = Entity::query()->create([
            'group_id' => $group->getKey(),
            'name_en' => 'Pending School',
            'name_ar' => 'Pending School',
            'registration_no' => 'SCH-001',
            'email' => 'school@example.com',
            'phone' => '0793111111',
            'status' => 'pending_review',
            'registration_type' => 'school',
            'metadata' => ['address' => 'Amman'],
        ]);

        $entity->users()->attach($user->getKey(), [
            'is_primary' => true,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        app(PermissionRegistrar::class)->setPermissionsTeamId($entity->getKey());
        $user->assignRole('applicant_owner');
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);

        $response = $this->from(route('login'))->post(route('login.store'), [
            'identifier' => 'SCH-001',
            'password' => 'password123',
        ]);

        $response
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors([
                'identifier' => 'The provided login credentials are invalid.',
            ]);

        $this->assertGuest();
    }

    public function test_pending_ngo_user_cannot_sign_in_before_admin_approval(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $group = Group::query()->where('code', 'organizations')->firstOrFail();

        $user = User::query()->create([
            'name' => 'Pending NGO',
            'username' => 'pending-ngo',
            'email' => 'ngo@example.com',
            'phone' => '0793222222',
            'status' => 'pending_review',
            'registration_type' => 'ngo',
            'password' => Hash::make('password123'),
        ]);

        $entity = Entity::query()->create([
            'group_id' => $group->getKey(),
            'name_en' => 'Pending NGO',
            'name_ar' => 'Pending NGO',
            'registration_no' => 'NGO-001',
            'email' => 'ngo@example.com',
            'phone' => '0793222222',
            'status' => 'pending_review',
            'registration_type' => 'ngo',
            'metadata' => ['address' => 'Amman'],
        ]);

        $entity->users()->attach($user->getKey(), [
            'is_primary' => true,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        app(PermissionRegistrar::class)->setPermissionsTeamId($entity->getKey());
        $user->assignRole('applicant_owner');
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);

        $response = $this->from(route('login'))->post(route('login.store'), [
            'identifier' => 'NGO-001',
            'password' => 'password123',
        ]);

        $response
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors([
                'identifier' => 'The provided login credentials are invalid.',
            ]);

        $this->assertGuest();
    }

    public function test_login_requires_five_digit_otp_before_accessing_dashboard(): void
    {
        $this->seed(AccessControlSeeder::class);

        $entity = Entity::query()->where('code', 'rfc-jordan')->firstOrFail();

        $user = User::query()->create([
            'name' => 'RFC Reviewer',
            'username' => 'rfc_reviewer',
            'email' => 'reviewer@example.com',
            'national_id' => '4455667788',
            'phone' => '0791112233',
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

        $loginResponse = $this->post(route('login.store'), [
            'identifier' => 'reviewer@example.com',
            'password' => 'password123',
        ]);

        $loginResponse->assertRedirect(route('otp.create'));

        $otpCode = (string) session('otp_debug_code');

        $this->assertSame(5, strlen($otpCode));
        $this->assertGuest();

        $verifyResponse = $this->post(route('otp.store'), [
            'code' => $otpCode,
        ]);

        $verifyResponse->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_login_otp_cannot_be_resent_before_five_minute_cooldown_expires(): void
    {
        $this->seed(AccessControlSeeder::class);

        $entity = Entity::query()->where('code', 'rfc-jordan')->firstOrFail();

        $user = User::query()->create([
            'name' => 'RFC OTP Cooldown Tester',
            'username' => 'rfc_otp_cooldown',
            'email' => 'otp-cooldown@example.com',
            'national_id' => '5566778899',
            'phone' => '0791112255',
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

        $this->post(route('login.store'), [
            'identifier' => 'otp-cooldown@example.com',
            'password' => 'password123',
        ])->assertRedirect(route('otp.create'));

        $this->assertDatabaseCount('login_otps', 1);

        $this->post(route('otp.resend'))
            ->assertSessionHasErrors('resend');

        $this->assertDatabaseCount('login_otps', 1);

        $this->travel(301)->seconds();

        $this->post(route('otp.resend'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status');

        $this->assertDatabaseCount('login_otps', 1);
    }

    public function test_login_debug_otp_fallback_survives_sms_gateway_timeout(): void
    {
        $this->seed(AccessControlSeeder::class);

        config()->set('services.otp_debug_fallback', true);

        app()->instance(SmsService::class, new class extends SmsService
        {
            public function send(string $text, string $to): array
            {
                return [
                    'ok' => false,
                    'stage' => 'auth_failed',
                    'http' => null,
                    'raw' => null,
                    'msisdn' => '962791112244',
                ];
            }
        });

        $entity = Entity::query()->where('code', 'rfc-jordan')->firstOrFail();

        $user = User::query()->create([
            'name' => 'RFC Timeout Tester',
            'username' => 'rfc_timeout_tester',
            'email' => 'timeout@example.com',
            'national_id' => '1122334455',
            'phone' => '0791112244',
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

        $loginResponse = $this->post(route('login.store'), [
            'identifier' => 'timeout@example.com',
            'password' => 'password123',
        ]);

        $loginResponse
            ->assertRedirect(route('otp.create'))
            ->assertSessionHas('status', __('app.auth.otp_debug_fallback_status'));

        $this->assertSame(5, strlen((string) session('otp_debug_code')));
        $this->assertGuest();
    }

    public function test_failed_login_otp_delivery_does_not_start_the_resend_cooldown(): void
    {
        config()->set('services.otp_debug_fallback', false);
        $this->mock(SmsService::class)->shouldReceive('send')->once()->andReturn(['ok' => false]);
        $user = User::factory()->create(['phone' => '0791112233', 'status' => 'active']);
        $this->withSession(['pending_auth_user_id' => $user->getKey()])
            ->post(route('otp.resend'))->assertSessionHasErrors('code');
        $this->assertDatabaseCount('login_otps', 0);
        $this->assertSame(0, app(OtpService::class)->resendAvailableIn($user));
    }

    public function test_only_a_valid_pending_login_code_returns_json_confirmation(): void
    {
        $user = User::factory()->create(['phone' => '0791112233', 'status' => 'active']);
        $code = app(OtpService::class)->issueLoginOtp($user)['code'];
        $wrong = $code === '00000' ? '00001' : '00000';

        $this->postJson(route('otp.store'), ['code' => $code])->assertUnauthorized();
        $this->withSession(['pending_auth_user_id' => $user->getKey()])
            ->postJson(route('otp.store'), ['code' => $wrong])
            ->assertUnprocessable()->assertJsonValidationErrors('code')->assertJsonMissing(['verified' => true]);
        $this->assertGuest();
        $this->postJson(route('otp.store'), ['code' => $code])
            ->assertOk()->assertExactJson(['verified' => true, 'redirect' => route('dashboard')])
            ->assertSessionMissing('pending_auth_user_id');
        $this->assertAuthenticatedAs($user);
    }

    public function test_otp_page_marks_first_digit_for_autofocus(): void
    {
        $html = view('auth.verify-otp', [
            'maskedPhone' => '******2233',
            'debugCode' => '12345',
            'resendAvailableIn' => 300,
            'errors' => new ViewErrorBag,
        ])->render();

        $this->assertStringContainsString('data-index="0"', $html);
        $this->assertStringContainsString('autofocus', $html);
        $this->assertStringContainsString('data-otp-autofocus="true"', $html);
        $this->assertStringContainsString('inputmode="numeric"', $html);
        $this->assertStringContainsString('autocomplete="one-time-code"', $html);
        $this->assertStringContainsString('focus({ preventScroll: true })', $html);
        $this->assertStringContainsString('id="otp-resend-countdown"', $html);
        $this->assertStringContainsString('id="otp-resend-button"', $html);
        $this->assertStringContainsString('05:00', $html);
    }

    public function test_arabic_registration_validation_messages_are_localized(): void
    {
        $this->refreshApplicationWithLocale('ar');

        $response = $this->from('/ar/register')
            ->followingRedirects()
            ->post('/ar/register', [
                'registration_type' => 'student',
            ]);

        $response
            ->assertOk()
            ->assertSeeText('حقل البريد الإلكتروني مطلوب.')
            ->assertSeeText('حقل الرقم الوطني مطلوب.')
            ->assertSeeText('حقل رقم الهاتف مطلوب.')
            ->assertSeeText('حقل العنوان مطلوب.');
    }

    private function configureCompanyGsbServices(): void
    {
        config()->set('services.gsb.enabled', true);
        config()->set('services.gsb.client_id', 'client-id');
        config()->set('services.gsb.client_secret', 'client-secret');
        config()->set('services.gsb.services.ccd_company.enabled', true);
        config()->set('services.gsb.services.ccd_company.base_url', 'https://api-gateway.stg.gsb.gov.jo:9443');
        config()->set('services.gsb.services.ccd_company.path', '/porg-g2g/g2g/api/companies/CompanybyNo/{nationalNo}');
        config()->set('services.gsb.services.ccd_company.method', 'GET');
        config()->set('services.gsb.services.mit_services.enabled', true);
        config()->set('services.gsb.services.mit_services.base_url', 'https://api-gateway.stg.gsb.gov.jo:9443');
        config()->set('services.gsb.services.mit_services.path', '/porg-g2g/g2g/api/Registry/getIndividualRegistry');
        config()->set('services.gsb.services.mit_services.method', 'GET');
    }

    private function assertOrganizationRegistrationCreatesPendingAccount(
        string $registrationType,
        string $registrationNumber,
        string $email,
        string $phone,
        string $address,
    ): void {
        Storage::fake('local');
        $this->seed(AccessControlSeeder::class);

        $response = $this->post(route('register.store'), [
            'registration_type' => $registrationType,
            'entity_name' => ucfirst($registrationType).' Test Entity',
            'registration_number' => $registrationNumber,
            'email' => $email,
            'phone' => $phone,
            'address' => $address,
            'description' => ucfirst($registrationType).' registration test',
            'registration_document' => $this->fakePdf($registrationType.'-license.pdf', 250),
            'logo' => UploadedFile::fake()->image($registrationType.'-logo.png')->size(100),
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]);

        $response
            ->assertRedirect(route('register.submitted'));

        $entity = Entity::query()->where('registration_no', $registrationNumber)->firstOrFail();
        $user = User::query()->where('email', $email)->firstOrFail();

        $this->assertSame($registrationType, $entity->registration_type);
        $this->assertSame($registrationType, $user->registration_type);
        $this->assertDatabaseHas('notifications', ['type' => RegistrationSubmittedNotification::class]);
        $this->assertSame('pending_review', $entity->status);
        $this->assertSame('pending_review', $user->status);
        $this->assertSame($address, data_get($entity->metadata, 'address'));
        Storage::disk('local')->assertExists((string) data_get($entity->metadata, 'registration_document_path'));
        Storage::disk('local')->assertExists((string) data_get($entity->metadata, 'logo_path'));
        $this->assertSame($registrationType.'-logo.png', data_get($entity->metadata, 'logo_name'));
    }
}
