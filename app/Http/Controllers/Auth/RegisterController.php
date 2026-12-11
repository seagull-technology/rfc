<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Entity;
use App\Models\Group;
use App\Models\User;
use App\Notifications\RegistrationSubmittedNotification;
use App\Services\CompanyRegistrationLookupService;
use App\Services\RoleAssignmentService;
use App\Services\StudentRegistrationLookupService;
use App\Support\NotificationRecipients;
use App\Support\PasswordPolicy;
use App\Support\PhoneNumber;
use App\Support\RegistrationValidationAudit;
use App\Support\UploadedFileStorage;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class RegisterController extends Controller
{
    /** @var array<int, string> */
    private array $registrationFiles = [];

    public function index(): View
    {
        return view('auth.register', [
            'activeRegistrationType' => old('registration_type', 'student'),
            'registrationTypes' => $this->registrationTypes(),
        ]);
    }

    public function store(
        Request $request,
        RoleAssignmentService $roleAssignmentService,
        StudentRegistrationLookupService $studentLookupService,
        CompanyRegistrationLookupService $companyLookupService,
    ): RedirectResponse {
        $this->registrationFiles = [];

        try {
            $request->validate([
                'registration_type' => ['required', Rule::in(array_keys($this->registrationTypes()))],
            ]);

            $registrationType = (string) $request->input('registration_type');

            if ($registrationType === 'student') {
                return $this->storeStudent($request, $roleAssignmentService, $studentLookupService);
            }

            if ($registrationType === 'company') {
                return $this->storeCompany($request, $roleAssignmentService, $companyLookupService);
            }

            return $this->storeOrganizationLike($request, $roleAssignmentService, $registrationType);
        } catch (UniqueConstraintViolationException $exception) {
            $this->removeFailedRegistrationFiles();

            // A concurrent registration may claim the identity after the availability check.
            $identifier = $registrationType === 'student'
                ? (string) $request->input('national_id')
                : (string) $request->input('registration_number');

            if ($this->registrationIdentityExists(
                userFields: [
                    'email' => (string) $request->input('email'),
                    'phone' => [PhoneNumber::normalize((string) $request->input('phone')), (string) $request->input('phone')],
                    'username' => $this->makeUsername($registrationType, $identifier),
                ] + ($registrationType === 'student' ? ['national_id' => $identifier] : []),
                entityFields: [$registrationType === 'student' ? 'national_id' : 'registration_no' => $identifier],
            )) {
                return $this->registrationAcknowledgement($request);
            }

            throw $exception;
        } catch (ValidationException $exception) {
            $this->removeFailedRegistrationFiles();
            RegistrationValidationAudit::record($request, $exception->errors());

            throw $exception;
        } catch (Throwable $exception) {
            $this->removeFailedRegistrationFiles();

            throw $exception;
        }
    }

    private function storeStudent(
        Request $request,
        RoleAssignmentService $roleAssignmentService,
        StudentRegistrationLookupService $studentLookupService,
    ): RedirectResponse {
        $normalizedBirthDate = $studentLookupService->normalizeBirthDate((string) $request->input('birth_date'));

        if ($normalizedBirthDate !== null) {
            $request->merge(['birth_date' => $normalizedBirthDate]);
        }

        $data = $request->validate([
            'registration_type' => ['required', 'in:student'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'national_id' => ['required', 'regex:/^\d{10}$/'],
            'birth_date' => ['required', 'date_format:Y-m-d', 'before:today'],
            'phone' => ['required', 'regex:/^\d{10}$/'],
            'address' => ['required', 'string', 'max:255'],
            'logo' => $this->logoValidationRules(),
            'student_lookup_verified' => ['accepted'],
            'password' => array_merge(['required', 'confirmed'], $this->passwordRules()),
        ], array_merge([
            'national_id.regex' => __('app.auth.national_id_digits'),
            'phone.regex' => __('app.auth.phone_digits'),
        ], $this->logoValidationMessages()));

        $lookupState = $request->session()->get(StudentRegistrationLookupService::SESSION_KEY);

        if (! $studentLookupService->lookupStateMatches(
            is_array($lookupState) ? $lookupState : null,
            $data['national_id'],
            $data['birth_date'],
        )) {
            throw ValidationException::withMessages([
                'national_id' => __('app.auth.student_lookup_required'),
            ]);
        }

        return app(Timebox::class)->call(function () use ($request, $data, $roleAssignmentService, $lookupState): RedirectResponse {
            $data['phone'] = PhoneNumber::normalize($data['phone']);
            $passwordHash = Hash::make($data['password']);

            if ($this->registrationIdentityExists(
                userFields: [
                    'email' => $data['email'],
                    'national_id' => $data['national_id'],
                    'phone' => [$data['phone'], (string) $request->input('phone')],
                ],
                entityFields: ['national_id' => $data['national_id']],
            )) {
                return $this->registrationAcknowledgement($request);
            }

            $data = array_merge($data, (array) data_get($lookupState, 'data', []));
            $username = $this->makeUsername('student', $data['national_id']);
            $logo = $data['logo'] ?? null;

            DB::transaction(function () use ($data, $roleAssignmentService, $username, $logo, $passwordHash): void {
                $group = Group::query()->where('code', 'individuals')->firstOrFail();

                $user = User::query()->create([
                    'name' => $data['full_name'],
                    'username' => $username,
                    'email' => $data['email'],
                    'national_id' => $data['national_id'],
                    'phone' => $data['phone'],
                    'status' => 'pending_review',
                    'registration_type' => 'student',
                    'password' => $passwordHash,
                ]);

                $entity = Entity::query()->create([
                    'group_id' => $group->getKey(),
                    'name_en' => $data['full_name'],
                    'name_ar' => $data['full_name'],
                    'national_id' => $data['national_id'],
                    'email' => $data['email'],
                    'phone' => $data['phone'],
                    'registration_type' => 'student',
                    'status' => 'pending_review',
                    'metadata' => array_merge([
                        'birth_date' => $data['birth_date'],
                        'gender' => $data['gender'],
                        'nationality' => $data['nationality'],
                        'university_name' => $data['university_name'],
                        'major' => $data['major'],
                        'degree' => $data['degree'] ?? null,
                        'student_status' => $data['student_status'] ?? null,
                        'student_id' => $data['student_id'] ?? null,
                        'university_type' => $data['university_type'] ?? null,
                        'university_governorate' => $data['university_governorate'] ?? null,
                        'city' => $data['city'] ?? null,
                        'address' => $data['address'],
                    ], $this->logoMetadata($logo, 'student')),
                ]);

                $entity->users()->attach($user->getKey(), [
                    'is_primary' => true,
                    'status' => 'active',
                    'joined_at' => now(),
                ]);

                $roleAssignmentService->assignToEntity($user, $entity, 'applicant_owner');
                $this->notifyReviewers($entity);
            });

            return $this->registrationAcknowledgement($request);
        }, 1_000_000);
    }

    private function storeCompany(
        Request $request,
        RoleAssignmentService $roleAssignmentService,
        CompanyRegistrationLookupService $companyLookupService,
    ): RedirectResponse {
        $data = $request->validate([
            'registration_type' => ['required', 'in:company'],
            'registration_number' => ['required', 'regex:/^\d{1,10}$/'],
            'entity_name' => ['nullable', 'string', 'max:255'],
            'company_registration_date' => ['nullable', 'date'],
            'company_lookup_registration_date' => [$companyLookupService->requiresRegistrationDate() ? 'required' : 'nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'company_capital' => ['nullable', 'numeric', 'min:0'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'phone' => ['required', 'regex:/^\d{10}$/'],
            'address' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'registration_document' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
            'logo' => $this->logoValidationRules(),
            'company_lookup_verified' => ['accepted'],
            'password' => array_merge(['required', 'confirmed'], $this->passwordRules()),
        ], array_merge([
            'registration_number.regex' => __('app.auth.organization_national_id_digits'),
            'phone.regex' => __('app.auth.phone_digits'),
        ], $this->logoValidationMessages()));

        $lookupState = $request->session()->get(CompanyRegistrationLookupService::SESSION_KEY);

        if (! $companyLookupService->lookupStateMatches(is_array($lookupState) ? $lookupState : null, $data['registration_number'], $data['company_lookup_registration_date'] ?? null)) {
            throw ValidationException::withMessages([
                'registration_number' => __('app.auth.company_lookup_required'),
            ]);
        }

        if (data_get($lookupState, 'meta.source') === 'gsb_mit_services'
            && data_get($lookupState, 'meta.name_requires_review') === true
            && data_get($lookupState, 'data.entity_name') === null) {
            $name = trim($data['entity_name'] ?? '');
            if (! preg_match('/\p{L}/u', $name) || in_array(strtolower($name), ['null', 'n/a'], true)) {
                throw ValidationException::withMessages(['entity_name' => __('app.auth.company_name_manual')]);
            }

            $lookupState['data']['entity_name'] = $name;
            $data['company_name_source'] = 'applicant';
        }

        return app(Timebox::class)->call(function () use ($request, $data, $roleAssignmentService, $lookupState): RedirectResponse {
            $data['phone'] = PhoneNumber::normalize($data['phone']);
            $passwordHash = Hash::make($data['password']);

            if ($this->registrationIdentityExists(
                userFields: ['email' => $data['email'], 'phone' => [$data['phone'], (string) $request->input('phone')]],
                entityFields: ['registration_no' => $data['registration_number']],
            )) {
                return $this->registrationAcknowledgement($request);
            }

            $data = array_merge($data, (array) data_get($lookupState, 'data', []));
            $data['company_registry_source'] = data_get($lookupState, 'meta.source');
            $username = $this->makeUsername('company', $data['registration_number']);
            $document = $data['registration_document'];
            $documentPath = $this->storeRegistrationDocument($document, 'company');
            $logo = $data['logo'] ?? null;

            DB::transaction(function () use ($data, $roleAssignmentService, $username, $documentPath, $document, $logo, $passwordHash): void {
                $group = Group::query()->where('code', 'organizations')->firstOrFail();

                $user = User::query()->create([
                    'name' => $data['entity_name'],
                    'username' => $username,
                    'email' => $data['email'],
                    'national_id' => null,
                    'phone' => $data['phone'],
                    'status' => 'pending_review',
                    'registration_type' => 'company',
                    'password' => $passwordHash,
                ]);

                $entity = Entity::query()->create([
                    'group_id' => $group->getKey(),
                    'name_en' => $data['entity_name'],
                    'name_ar' => $data['entity_name'],
                    'registration_no' => $data['registration_number'],
                    'email' => $data['email'],
                    'phone' => $data['phone'],
                    'registration_type' => 'company',
                    'status' => 'pending_review',
                    'metadata' => array_filter(array_merge([
                        'address' => $data['address'],
                        'description' => $data['description'] ?? null,
                        'company_registration_date' => $data['company_registration_date'],
                        'company_capital' => $data['company_capital'],
                        'organization_type' => $data['organization_type'] ?? null,
                        'governorate' => $data['governorate'] ?? null,
                        'commercial_registration_number' => $data['commercial_registration_number'] ?? null,
                        'company_registry_source' => data_get($data, 'company_registry_source'),
                        'company_name_source' => $data['company_name_source'] ?? null,
                        'registration_document_path' => $documentPath,
                        'registration_document_name' => $document->getClientOriginalName(),
                        'registration_document_mime' => $document->getClientMimeType(),
                    ], $this->logoMetadata($logo, 'company')), static fn ($value) => $value !== null && $value !== ''),
                ]);

                $entity->users()->attach($user->getKey(), [
                    'is_primary' => true,
                    'status' => 'active',
                    'joined_at' => now(),
                ]);

                $roleAssignmentService->assignToEntity($user, $entity, 'applicant_owner');
                $this->notifyReviewers($entity);
            });

            return $this->registrationAcknowledgement($request);
        }, 1_000_000);
    }

    private function storeOrganizationLike(
        Request $request,
        RoleAssignmentService $roleAssignmentService,
        string $registrationType,
    ): RedirectResponse {
        $data = $request->validate([
            'registration_type' => ['required', Rule::in(['company', 'ngo', 'school'])],
            'entity_name' => ['required', 'string', 'max:255'],
            'registration_number' => ['required', 'string', 'max:50'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'phone' => ['required', 'regex:/^\d{10}$/'],
            'address' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'registration_document' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
            'logo' => $this->logoValidationRules(),
            'password' => array_merge(['required', 'confirmed'], $this->passwordRules()),
        ], array_merge([
            'phone.regex' => __('app.auth.phone_digits'),
        ], $this->logoValidationMessages()));

        return app(Timebox::class)->call(function () use ($request, $data, $roleAssignmentService, $registrationType): RedirectResponse {
            $data['phone'] = PhoneNumber::normalize($data['phone']);
            $passwordHash = Hash::make($data['password']);

            if ($this->registrationIdentityExists(
                userFields: ['email' => $data['email'], 'phone' => [$data['phone'], (string) $request->input('phone')]],
                entityFields: ['registration_no' => $data['registration_number']],
            )) {
                return $this->registrationAcknowledgement($request);
            }
            $username = $this->makeUsername($registrationType, $data['registration_number']);
            $document = $data['registration_document'];
            $documentPath = $this->storeRegistrationDocument($document, $registrationType);
            $logo = $data['logo'] ?? null;

            DB::transaction(function () use ($data, $roleAssignmentService, $registrationType, $username, $documentPath, $document, $logo, $passwordHash): void {
                $group = Group::query()->where('code', 'organizations')->firstOrFail();

                $user = User::query()->create([
                    'name' => $data['entity_name'],
                    'username' => $username,
                    'email' => $data['email'],
                    'national_id' => null,
                    'phone' => $data['phone'],
                    'status' => 'pending_review',
                    'registration_type' => $registrationType,
                    'password' => $passwordHash,
                ]);

                $entity = Entity::query()->create([
                    'group_id' => $group->getKey(),
                    'name_en' => $data['entity_name'],
                    'name_ar' => $data['entity_name'],
                    'registration_no' => $data['registration_number'],
                    'email' => $data['email'],
                    'phone' => $data['phone'],
                    'registration_type' => $registrationType,
                    'status' => 'pending_review',
                    'metadata' => array_filter(array_merge([
                        'address' => $data['address'],
                        'description' => $data['description'] ?? null,
                        'registration_document_path' => $documentPath,
                        'registration_document_name' => $document->getClientOriginalName(),
                        'registration_document_mime' => $document->getClientMimeType(),
                    ], $this->logoMetadata($logo, $registrationType)), static fn ($value) => $value !== null && $value !== ''),
                ]);

                $entity->users()->attach($user->getKey(), [
                    'is_primary' => true,
                    'status' => 'active',
                    'joined_at' => now(),
                ]);

                $roleAssignmentService->assignToEntity($user, $entity, 'applicant_owner');
                $this->notifyReviewers($entity);
            });

            return $this->registrationAcknowledgement($request);
        }, 1_000_000);
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function registrationTypes(): array
    {
        return [
            'student' => [
                'tab_id' => 'home-justify',
                'tab_link_id' => 'home-tab-justify',
                'label' => __('app.auth.register_tabs.student'),
                'submit_label' => __('app.auth.register_submit.student'),
            ],
            'company' => [
                'tab_id' => 'profile-justify',
                'tab_link_id' => 'profile-tab-justify',
                'label' => __('app.auth.register_tabs.company'),
                'submit_label' => __('app.auth.register_submit.company'),
            ],
            'ngo' => [
                'tab_id' => 'ngo-justify',
                'tab_link_id' => 'ngo-tab-justify',
                'label' => __('app.auth.register_tabs.ngo'),
                'submit_label' => __('app.auth.register_submit.ngo'),
            ],
            'school' => [
                'tab_id' => 'school-justify',
                'tab_link_id' => 'school-tab-justify',
                'label' => __('app.auth.register_tabs.school'),
                'submit_label' => __('app.auth.register_submit.school'),
            ],
        ];
    }

    private function notifyReviewers(Entity $entity): void
    {
        Notification::send(NotificationRecipients::registrationReviewers(), new RegistrationSubmittedNotification($entity));
    }

    private function makeUsername(string $registrationType, string $identifier): string
    {
        $normalizedIdentifier = Str::of(Str::lower($identifier))
            ->replaceMatches('/[^a-z0-9]+/', '-')
            ->trim('-')
            ->value();

        return Str::limit($registrationType.'-'.$normalizedIdentifier, 50, '');
    }

    /**
     * @param  array<string, string|array<int, string>>  $userFields
     * @param  array<string, string|array<int, string>>  $entityFields
     */
    private function registrationIdentityExists(array $userFields, array $entityFields): bool
    {
        $userExists = User::withTrashed()
            ->where(function ($query) use ($userFields): void {
                foreach ($userFields as $field => $value) {
                    $query->orWhereIn($field, array_values(array_unique((array) $value)));
                }
            })
            ->exists();
        $entityExists = Entity::withTrashed()
            ->where(function ($query) use ($entityFields): void {
                foreach ($entityFields as $field => $value) {
                    $query->orWhereIn($field, array_values(array_unique((array) $value)));
                }
            })
            ->exists();

        return $userExists || $entityExists;
    }

    private function registrationAcknowledgement(Request $request): RedirectResponse
    {
        $request->session()->forget([
            StudentRegistrationLookupService::SESSION_KEY,
            CompanyRegistrationLookupService::SESSION_KEY,
        ]);

        return redirect()->route('register.submitted');
    }

    private function storeRegistrationDocument(UploadedFile $document, string $registrationType): string
    {
        return $this->storeRegistrationFile($document, 'registration-documents/'.$registrationType);
    }

    private function storeRegistrationFile(UploadedFile $file, string $directory): string
    {
        $path = UploadedFileStorage::store($file, $directory);
        $this->registrationFiles[] = $path;

        return $path;
    }

    private function removeFailedRegistrationFiles(): void
    {
        foreach ($this->registrationFiles as $path) {
            Storage::disk('local')->delete($path);
        }

        $this->registrationFiles = [];
    }

    /**
     * @return array<int, string>
     */
    private function logoValidationRules(): array
    {
        return ['nullable', 'file', 'image', 'mimes:png', 'mimetypes:image/png', 'max:2048'];
    }

    /**
     * @return array<string, string>
     */
    private function logoValidationMessages(): array
    {
        return [
            'logo.image' => __('app.auth.logo_png_only'),
            'logo.mimes' => __('app.auth.logo_png_only'),
            'logo.mimetypes' => __('app.auth.logo_png_only'),
            'logo.max' => __('app.auth.logo_max_size'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function logoMetadata(mixed $logo, string $registrationType): array
    {
        if (! $logo instanceof UploadedFile) {
            return [];
        }

        return [
            'logo_path' => $this->storeRegistrationFile($logo, 'registration-logos/'.$registrationType),
            'logo_name' => $logo->getClientOriginalName(),
            'logo_mime' => $logo->getClientMimeType(),
            'logo_size' => $logo->getSize(),
        ];
    }

    /**
     * @return array<int, \Illuminate\Contracts\Validation\Rule|string>
     */
    private function passwordRules(): array
    {
        return [
            PasswordPolicy::rule(),
        ];
    }
}
