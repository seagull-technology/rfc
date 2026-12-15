<?php

use App\Http\Controllers\Admin\AdminDashboardController;
use App\Http\Controllers\Admin\ApplicationManagementController;
use App\Http\Controllers\Admin\ApprovalRoutingRuleController;
use App\Http\Controllers\Admin\AuthorityEscalationController;
use App\Http\Controllers\Admin\ContactCenterController as AdminContactCenterController;
use App\Http\Controllers\Admin\EntityManagementController;
use App\Http\Controllers\Admin\FilmingLocationLookupController;
use App\Http\Controllers\Admin\FormLookupOptionController;
use App\Http\Controllers\Admin\GroupManagementController;
use App\Http\Controllers\Admin\IntegrationDiagnosticsController;
use App\Http\Controllers\Admin\NationalityLookupController;
use App\Http\Controllers\Admin\NotificationCenterController;
use App\Http\Controllers\Admin\PermitRegistryController;
use App\Http\Controllers\Admin\ProducerDirectoryController;
use App\Http\Controllers\Admin\ReportsController;
use App\Http\Controllers\Admin\ScoutingRequestManagementController;
use App\Http\Controllers\Admin\UserManagementController;
use App\Http\Controllers\Admin\WorkAndReleaseLookupController;
use App\Http\Controllers\ApplicationAnnexAttachmentController;
use App\Http\Controllers\ApplicationController;
use App\Http\Controllers\ApplicationCrewIdentityLookupController;
use App\Http\Controllers\ApplicationPersonalDetailsLookupController;
use App\Http\Controllers\Auth\CompanyLookupController;
use App\Http\Controllers\Auth\ForgotPasswordController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\LogoutController;
use App\Http\Controllers\Auth\OrganizationLookupController;
use App\Http\Controllers\Auth\OtpController;
use App\Http\Controllers\Auth\PasswordResetOtpController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\Auth\ResetPasswordController;
use App\Http\Controllers\Auth\SanadLoginController;
use App\Http\Controllers\Auth\StudentLookupController;
use App\Http\Controllers\Authority\ApplicationInboxController;
use App\Http\Controllers\CompanyEmployeeController;
use App\Http\Controllers\ContactCenterController;
use App\Http\Controllers\CurrentEntityController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\NotificationRedirectController;
use App\Http\Controllers\PermitVerificationController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RegistrationCompletionController;
use App\Http\Controllers\RfcStaffController;
use App\Http\Controllers\ScoutingRequestController;
use App\Http\Controllers\StaffProfileController;
use App\Http\Middleware\RestrictRfcSupport;
use Illuminate\Support\Facades\Route;
use Mcamara\LaravelLocalization\Facades\LaravelLocalization;

Route::group([
    'prefix' => LaravelLocalization::setLocale(),
    'middleware' => ['localize', 'localeSessionRedirect', 'localizationRedirect'],
], function (): void {
    Route::get('/', function () {
        return auth()->check()
            ? redirect()->route('dashboard')
            : redirect()->route('login');
    })->name('home');

    Route::middleware('guest')->group(function (): void {
        Route::get('/sign-in', [LoginController::class, 'create'])->name('login');
        Route::post('/sign-in', [LoginController::class, 'store'])
            ->middleware('throttle:login')
            ->name('login.store');
        Route::get('/sign-in/sanad', [SanadLoginController::class, 'redirectToProvider'])
            ->middleware('throttle:10,1')
            ->name('sanad.redirect');
        Route::get('/sign-in/sanad/callback', [SanadLoginController::class, 'callback'])
            ->middleware('throttle:20,1')
            ->name('sanad.callback');
        Route::get('/forgot-password', [ForgotPasswordController::class, 'create'])->name('password.request');
        Route::post('/forgot-password', [ForgotPasswordController::class, 'store'])
            ->middleware('throttle:password-reset')
            ->name('password.otp.send');
        Route::get('/forgot-password/verify-otp', [PasswordResetOtpController::class, 'create'])->name('password.otp.create');
        Route::post('/forgot-password/verify-otp', [PasswordResetOtpController::class, 'store'])
            ->middleware('throttle:otp-verify')
            ->name('password.otp.store');
        Route::post('/forgot-password/verify-otp/resend', [PasswordResetOtpController::class, 'resend'])
            ->middleware('throttle:otp-resend')
            ->name('password.otp.resend');
        Route::get('/reset-password/{token}', [ResetPasswordController::class, 'create'])->name('password.reset');
        Route::post('/reset-password', [ResetPasswordController::class, 'store'])
            ->middleware('throttle:password-reset-complete')
            ->name('password.store');

        Route::get('/verify-otp', [OtpController::class, 'create'])->name('otp.create');
        Route::post('/verify-otp', [OtpController::class, 'store'])
            ->middleware('throttle:otp-verify')
            ->name('otp.store');
        Route::post('/verify-otp/resend', [OtpController::class, 'resend'])
            ->middleware('throttle:otp-resend')
            ->name('otp.resend');

        Route::get('/register', [RegisterController::class, 'index'])->name('register');
        Route::view('/register/submitted', 'auth.registration-submitted')->name('register.submitted');
        Route::post('/register', [RegisterController::class, 'store'])->middleware('throttle:registration')->name('register.store');
        Route::post('/register/company/lookup', CompanyLookupController::class)->middleware('throttle:registration-lookup')->name('register.company.lookup');
        Route::post('/register/student/lookup', StudentLookupController::class)->middleware('throttle:registration-lookup')->name('register.student.lookup');
        Route::get('/register/individual', fn () => redirect()->route('register'))->name('register.individual.create');
        Route::get('/register/organization', fn () => redirect()->route('register'))->name('register.organization.create');
        Route::post('/register/organization/lookup', OrganizationLookupController::class)->middleware('throttle:registration-lookup')->name('register.organization.lookup');
        Route::post('/register/organization', [RegisterController::class, 'store'])->middleware('throttle:registration')->name('register.organization.store');
        Route::post('/register/individual', [RegisterController::class, 'store'])->middleware('throttle:registration')->name('register.individual.store');

        Route::get('/registration/link/{entity}/complete', [RegistrationCompletionController::class, 'editViaSignedLink'])
            ->middleware('signed')
            ->name('registration.completion.link.edit');
        Route::post('/registration/link/{entity}/complete', [RegistrationCompletionController::class, 'updateViaSignedLink'])
            ->middleware(['signed', 'throttle:registration'])
            ->name('registration.completion.link.update');
    });

    Route::get('/permit-verification', [PermitVerificationController::class, 'index'])->name('permits.verify');
    Route::get('/permit-verification/{permit}', [PermitVerificationController::class, 'showSigned'])
        ->middleware('signed')
        ->name('permits.verify.signed');

    Route::middleware(['auth', 'throttle:authenticated-write', RestrictRfcSupport::class])->group(function (): void {
        Route::get('/staff/profile', [StaffProfileController::class, 'show'])->name('staff.profile.show');
        Route::post('/staff/profile', [StaffProfileController::class, 'update'])->name('staff.profile.update');
        Route::get('/staff/profile/image', [StaffProfileController::class, 'image'])->name('staff.profile.image');
        Route::post('/staff/profile/password', [StaffProfileController::class, 'password'])
            ->middleware('throttle:5,1,staff-password:')->name('staff.profile.password');
        Route::get('/rfc/staff', [RfcStaffController::class, 'index'])->name('rfc.staff.index');
        Route::get('/rfc/staff/create', [RfcStaffController::class, 'form'])->name('rfc.staff.create');
        Route::post('/rfc/staff', [RfcStaffController::class, 'save'])->name('rfc.staff.store');
        Route::get('/rfc/staff/{member}', [RfcStaffController::class, 'form'])->whereNumber('member')->name('rfc.staff.edit');
        Route::post('/rfc/staff/{member}', [RfcStaffController::class, 'save'])->whereNumber('member')->name('rfc.staff.update');
        Route::get('/dashboard', DashboardController::class)->name('dashboard');
        Route::post('/context/entity', CurrentEntityController::class)->name('context.entity.update');
        Route::get('/registration/complete', [RegistrationCompletionController::class, 'edit'])->name('registration.completion.edit');
        Route::post('/registration/complete', [RegistrationCompletionController::class, 'update'])->name('registration.completion.update');
        Route::get('/profile', ProfileController::class)->name('profile.show');
        Route::get('/profile/logo', [ProfileController::class, 'logo'])->name('profile.logo');
        Route::get('/entities/{entity}/logo', [ProfileController::class, 'entityLogo'])->name('entities.logo');
        Route::post('/profile/account', [ProfileController::class, 'updateAccount'])->name('profile.account.update');
        Route::post('/profile/contact', [ProfileController::class, 'updateContact'])->name('profile.contact.update');
        Route::post('/profile/official-change-request', [ProfileController::class, 'storeOfficialChangeRequest'])->name('profile.official-change-request.store');
        Route::post('/profile/foreign-producer/applications/{application}/declaration', [ProfileController::class, 'signForeignProducerDeclaration'])
            ->name('profile.foreign-producer.applications.declaration.store');
        Route::post('/logout', [LogoutController::class, 'store'])->name('logout');
        Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
        Route::post('/notifications/read', [NotificationController::class, 'markAllAsRead'])->name('notifications.read');
        Route::get('/notifications/{notification}', NotificationRedirectController::class)->name('notifications.redirect');
        Route::get('/contact-center', [ContactCenterController::class, 'index'])->name('contact-center.index');
        Route::get('/contact-center/messages/{message}/download', [ContactCenterController::class, 'download'])->name('contact-center.messages.download');

        Route::get('/company/team', [CompanyEmployeeController::class, 'index'])->name('company.employees.index');
        Route::post('/company/team', [CompanyEmployeeController::class, 'store'])->name('company.employees.store');
        Route::post('/company/team/{member}/update', [CompanyEmployeeController::class, 'update'])->name('company.employees.update');
        Route::post('/company/team/{member}/status', [CompanyEmployeeController::class, 'updateStatus'])->name('company.employees.status');

        Route::get('/applications', [ApplicationController::class, 'index'])->name('applications.index');
        Route::post('/applications/personal-details/lookup', ApplicationPersonalDetailsLookupController::class)
            ->middleware('throttle:government-lookup')
            ->name('applications.personal-details.lookup');
        Route::post('/applications/crew/identity-lookup', ApplicationCrewIdentityLookupController::class)
            ->middleware('throttle:government-lookup')
            ->name('applications.crew.identity.lookup');
        Route::get('/applications/{application}/annex/personal-details/{person}/attachments/{attachment}', ApplicationAnnexAttachmentController::class)
            ->name('applications.annex.personal-details.attachments.download');
        Route::get('/applications/create', [ApplicationController::class, 'create'])->name('applications.create');
        Route::post('/applications', [ApplicationController::class, 'store'])->name('applications.store');
        Route::get('/applications/{application}', [ApplicationController::class, 'show'])->name('applications.show');
        Route::get('/applications/{application}/forms/print', [ApplicationController::class, 'printForms'])->name('applications.forms.print');
        Route::get('/applications/{application}/edit', [ApplicationController::class, 'edit'])->name('applications.edit');
        Route::post('/applications/{application}/update', [ApplicationController::class, 'update'])->name('applications.update');
        Route::post('/applications/{application}/annex', [ApplicationController::class, 'updateAnnex'])->name('applications.annex.update');
        Route::post('/applications/{application}/wrap-report', [ApplicationController::class, 'updateWrapReport'])->name('applications.wrap-report.update');
        Route::post('/applications/{application}/submit', [ApplicationController::class, 'submit'])->name('applications.submit');
        Route::post('/applications/{application}/documents', [ApplicationController::class, 'storeDocument'])
            ->middleware('throttle:content-submission')
            ->name('applications.documents.store');
        Route::get('/applications/{application}/documents/{document}/download', [ApplicationController::class, 'downloadDocument'])->name('applications.documents.download');
        Route::post('/applications/{application}/correspondence', [ApplicationController::class, 'storeCorrespondence'])
            ->middleware('throttle:content-submission')
            ->name('applications.correspondence.store');
        Route::get('/applications/{application}/correspondence/{correspondence}/download', [ApplicationController::class, 'downloadCorrespondenceAttachment'])->name('applications.correspondence.download');
        Route::get('/applications/{application}/change-requests/{changeRequest}/attachment', [ApplicationController::class, 'downloadChangeRequestAttachment'])->name('applications.change-requests.attachment.download');
        Route::get('/applications/{application}/final-letter/download', [ApplicationController::class, 'downloadFinalLetter'])->name('applications.final-letter.download');
        Route::get('/applications/{application}/final-letter/print', [ApplicationController::class, 'printFinalLetter'])->name('applications.final-letter.print');

        Route::get('/scouting-requests', [ScoutingRequestController::class, 'index'])->name('scouting-requests.index');
        Route::get('/scouting-requests/create', [ScoutingRequestController::class, 'create'])->name('scouting-requests.create');
        Route::post('/scouting-requests', [ScoutingRequestController::class, 'store'])->name('scouting-requests.store');
        Route::get('/scouting-requests/{scoutingRequest}', [ScoutingRequestController::class, 'show'])->name('scouting-requests.show');
        Route::get('/scouting-requests/{scoutingRequest}/edit', [ScoutingRequestController::class, 'edit'])->name('scouting-requests.edit');
        Route::post('/scouting-requests/{scoutingRequest}/update', [ScoutingRequestController::class, 'update'])->name('scouting-requests.update');
        Route::post('/scouting-requests/{scoutingRequest}/submit', [ScoutingRequestController::class, 'submit'])->name('scouting-requests.submit');
        Route::get('/scouting-requests/{scoutingRequest}/story-file/download', [ScoutingRequestController::class, 'downloadStory'])->name('scouting-requests.story-file.download');
        Route::post('/scouting-requests/{scoutingRequest}/correspondence', [ScoutingRequestController::class, 'storeCorrespondence'])
            ->middleware('throttle:content-submission')
            ->name('scouting-requests.correspondence.store');
        Route::get('/scouting-requests/{scoutingRequest}/correspondence/{correspondence}/download', [ScoutingRequestController::class, 'downloadCorrespondenceAttachment'])->name('scouting-requests.correspondence.download');

        Route::prefix('/authority')
            ->name('authority.')
            ->group(function (): void {
                Route::get('/applications', [ApplicationInboxController::class, 'index'])
                    ->middleware('permission:applications.view.entity')
                    ->name('applications.index');
                Route::get('/applications/export', [ApplicationInboxController::class, 'export'])
                    ->middleware('permission:applications.view.entity')
                    ->name('applications.export');
                Route::get('/applications/{application}', [ApplicationInboxController::class, 'show'])
                    ->middleware('permission:applications.view.entity')
                    ->name('applications.show');
                Route::get('/applications/{application}/forms/print', [ApplicationInboxController::class, 'printForms'])
                    ->middleware('permission:applications.view.entity')
                    ->name('applications.forms.print');
                Route::post('/applications/{application}/approval', [ApplicationInboxController::class, 'updateApproval'])
                    ->middleware('permission:applications.review')
                    ->name('applications.approval.update');
                Route::get('/applications/{application}/approvals/{approval}/attachment/download', [ApplicationInboxController::class, 'downloadApprovalAttachment'])
                    ->middleware('permission:applications.view.entity')
                    ->name('applications.approvals.attachment.download');
                Route::get('/applications/{application}/change-requests/{changeRequest}/attachment', [ApplicationInboxController::class, 'downloadChangeRequestAttachment'])
                    ->middleware('permission:applications.view.entity')
                    ->name('applications.change-requests.attachment.download');
                Route::post('/applications/{application}/correspondence', [ApplicationInboxController::class, 'storeCorrespondence'])
                    ->middleware('throttle:content-submission')
                    ->middleware('permission:applications.review')
                    ->name('applications.correspondence.store');
                Route::get('/applications/{application}/documents/{document}/download', [ApplicationInboxController::class, 'downloadDocument'])
                    ->middleware('permission:documents.view.entity')
                    ->name('applications.documents.download');
                Route::get('/applications/{application}/correspondence/{correspondence}/download', [ApplicationInboxController::class, 'downloadCorrespondenceAttachment'])
                    ->middleware('permission:applications.view.entity')
                    ->name('applications.correspondence.download');
            });

        Route::prefix('/control-panel')
            ->name('admin.')
            ->middleware('permission:access.admin-panel')
            ->group(function (): void {
                Route::get('/', AdminDashboardController::class)->name('dashboard');
                Route::get('/notifications/summary', [NotificationController::class, 'summary'])
                    ->name('notifications.summary');
                Route::get('/reports/export', [AdminDashboardController::class, 'export'])
                    ->middleware('permission:reports.export')
                    ->name('reports.export');
                Route::get('/reports', [ReportsController::class, 'index'])
                    ->middleware('permission:reports.view.all')
                    ->name('reports.index');
                Route::get('/reports/analytics/export', [ReportsController::class, 'export'])
                    ->middleware('permission:reports.export')
                    ->name('reports.analytics-export');

                Route::get('/producers', ProducerDirectoryController::class)
                    ->middleware('permission:applications.view.all')
                    ->name('producers.index');

                Route::get('/applications', [ApplicationManagementController::class, 'index'])
                    ->middleware('permission:applications.view.all')
                    ->name('applications.index');
                Route::get('/applications/export', [ApplicationManagementController::class, 'export'])
                    ->middleware('permission:applications.view.all')
                    ->name('applications.export');
                Route::get('/applications/{application}', [ApplicationManagementController::class, 'show'])
                    ->middleware('permission:applications.view.all')
                    ->name('applications.show');
                Route::get('/applications/{application}/forms/print', [ApplicationManagementController::class, 'printForms'])
                    ->middleware('permission:applications.view.all')
                    ->name('applications.forms.print');
                Route::post('/applications/{application}/review', [ApplicationManagementController::class, 'review'])
                    ->middleware('permission:applications.review')
                    ->name('applications.review');
                Route::post('/applications/{application}/annex-submissions/{annexSubmission}/review', [ApplicationManagementController::class, 'reviewAnnexSubmission'])
                    ->middleware('permission:applications.review')
                    ->name('applications.annex-submissions.review');
                Route::post('/applications/{application}/finalize', [ApplicationManagementController::class, 'finalize'])
                    ->middleware('permission:applications.approve')
                    ->name('applications.finalize');
                Route::post('/applications/{application}/assign', [ApplicationManagementController::class, 'assign'])
                    ->middleware('permission:applications.assign')
                    ->name('applications.assign');
                Route::post('/applications/{application}/approvals/{approval}/assign', [ApplicationManagementController::class, 'assignApproval'])
                    ->middleware('permission:applications.assign')
                    ->name('applications.approvals.assign');
                Route::post('/applications/{application}/documents/{document}/review', [ApplicationManagementController::class, 'reviewDocument'])
                    ->middleware('permission:applications.review')
                    ->name('applications.documents.review');
                Route::get('/applications/{application}/documents/{document}/download', [ApplicationManagementController::class, 'downloadDocument'])
                    ->middleware('permission:applications.view.all')
                    ->name('applications.documents.download');
                Route::get('/applications/{application}/approvals/{approval}/attachment/download', [ApplicationManagementController::class, 'downloadApprovalAttachment'])
                    ->middleware('permission:applications.view.all')
                    ->name('applications.approvals.attachment.download');
                Route::get('/applications/{application}/change-requests/{changeRequest}/attachment', [ApplicationManagementController::class, 'downloadChangeRequestAttachment'])
                    ->middleware('permission:applications.view.all')
                    ->name('applications.change-requests.attachment.download');
                Route::post('/applications/{application}/correspondence', [ApplicationManagementController::class, 'storeCorrespondence'])
                    ->middleware('throttle:content-submission')
                    ->middleware('permission:applications.review')
                    ->name('applications.correspondence.store');
                Route::post('/applications/{application}/official-letters/recipients', [ApplicationManagementController::class, 'changeLetterRecipient'])
                    ->middleware('permission:applications.review')
                    ->name('applications.official-letters.recipients');
                Route::post('/applications/{application}/official-letters', [ApplicationManagementController::class, 'storeOfficialLetter'])
                    ->middleware('permission:applications.review')
                    ->name('applications.official-letters.store');
                Route::put('/applications/{application}/official-letters/{letter}', [ApplicationManagementController::class, 'updateOfficialLetter'])
                    ->middleware('permission:applications.review')
                    ->name('applications.official-letters.update');
                Route::post('/applications/{application}/official-letters/{letter}/send', [ApplicationManagementController::class, 'sendOfficialLetter'])
                    ->middleware('permission:applications.review')
                    ->name('applications.official-letters.send');
                Route::get('/applications/{application}/official-letters/{letter}/print', [ApplicationManagementController::class, 'printOfficialLetter'])
                    ->middleware('permission:applications.view.all')
                    ->name('applications.official-letters.print');
                Route::get('/applications/{application}/correspondence/{correspondence}/download', [ApplicationManagementController::class, 'downloadCorrespondenceAttachment'])
                    ->middleware('permission:applications.view.all')
                    ->name('applications.correspondence.download');
                Route::get('/applications/{application}/final-letter/download', [ApplicationManagementController::class, 'downloadFinalLetter'])
                    ->middleware('permission:applications.view.all')
                    ->name('applications.final-letter.download');
                Route::get('/applications/{application}/final-letter/print', [ApplicationManagementController::class, 'printFinalLetter'])
                    ->middleware('permission:applications.view.all')
                    ->name('applications.final-letter.print');

                Route::get('/scouting-requests', [ScoutingRequestManagementController::class, 'index'])
                    ->middleware('permission:applications.view.all')
                    ->name('scouting-requests.index');
                Route::get('/scouting-requests/export', [ScoutingRequestManagementController::class, 'export'])
                    ->middleware('permission:applications.view.all')
                    ->name('scouting-requests.export');
                Route::get('/scouting-requests/{scoutingRequest}', [ScoutingRequestManagementController::class, 'show'])
                    ->middleware('permission:applications.view.all')
                    ->name('scouting-requests.show');
                Route::post('/scouting-requests/{scoutingRequest}/review', [ScoutingRequestManagementController::class, 'review'])
                    ->middleware('permission:applications.review')
                    ->name('scouting-requests.review');
                Route::post('/scouting-requests/{scoutingRequest}/correspondence', [ScoutingRequestManagementController::class, 'storeCorrespondence'])
                    ->middleware('throttle:content-submission')
                    ->middleware('permission:applications.review')
                    ->name('scouting-requests.correspondence.store');
                Route::get('/scouting-requests/{scoutingRequest}/correspondence/{correspondence}/download', [ScoutingRequestManagementController::class, 'downloadCorrespondenceAttachment'])
                    ->middleware('permission:applications.view.all')
                    ->name('scouting-requests.correspondence.download');
                Route::get('/scouting-requests/{scoutingRequest}/story-file/download', [ScoutingRequestManagementController::class, 'downloadStory'])
                    ->middleware('permission:applications.view.all')
                    ->name('scouting-requests.story-file.download');

                Route::get('/contact-center', [AdminContactCenterController::class, 'index'])
                    ->middleware('permission:applications.view.all')
                    ->name('contact-center.index');
                Route::post('/contact-center/messages', [AdminContactCenterController::class, 'store'])
                    ->middleware('throttle:content-submission')
                    ->middleware('permission:applications.review')
                    ->name('contact-center.messages.store');
                Route::get('/contact-center/messages/{message}/download', [AdminContactCenterController::class, 'download'])
                    ->middleware('permission:applications.view.all')
                    ->name('contact-center.messages.download');

                Route::get('/permits', [PermitRegistryController::class, 'index'])
                    ->middleware('permission:permits.view.all')
                    ->name('permits.index');
                Route::get('/permits/export', [PermitRegistryController::class, 'export'])
                    ->middleware('permission:permits.view.all')
                    ->name('permits.export');
                Route::get('/permits/{permit}', [PermitRegistryController::class, 'show'])
                    ->middleware('permission:permits.view.all')
                    ->name('permits.show');

                Route::get('/groups', [GroupManagementController::class, 'index'])
                    ->middleware('permission:groups.view')
                    ->name('groups.index');
                Route::post('/groups/roles/{role}/permissions', [GroupManagementController::class, 'updateRolePermissions'])
                    ->middleware('permission:permissions.manage')
                    ->name('groups.roles.permissions.update');

                Route::get('/notification-center', [NotificationCenterController::class, 'index'])
                    ->middleware('permission:notifications.view')
                    ->name('notification-center.index');
                Route::get('/notification-center/export', [NotificationCenterController::class, 'export'])
                    ->middleware('permission:notifications.view')
                    ->name('notification-center.export');
                Route::get('/notification-center/{notificationLog}', [NotificationCenterController::class, 'open'])
                    ->middleware('permission:notifications.view')
                    ->name('notification-center.open');

                Route::get('/integrations', [IntegrationDiagnosticsController::class, 'index'])
                    ->middleware('permission:settings.manage')
                    ->name('integrations.index');
                Route::post('/integrations/sms-test', [IntegrationDiagnosticsController::class, 'sendSmsTest'])
                    ->middleware('permission:settings.manage')
                    ->name('integrations.sms-test');
                Route::post('/integrations/company-registry-test', [IntegrationDiagnosticsController::class, 'lookupCompanyRegistry'])
                    ->middleware('permission:settings.manage')
                    ->name('integrations.company-registry-test');
                Route::post('/integrations/mohe-student-test', [IntegrationDiagnosticsController::class, 'lookupMoheStudent'])
                    ->middleware('permission:settings.manage')
                    ->name('integrations.mohe-student-test');
                Route::post('/integrations/sanad-status-test', [IntegrationDiagnosticsController::class, 'lookupSanadStatus'])
                    ->middleware('permission:settings.manage')
                    ->name('integrations.sanad-status-test');

                Route::middleware('permission:settings.manage|lookups.manage')->group(function (): void {
                    Route::get('/nationalities', [NationalityLookupController::class, 'index'])
                        ->name('nationalities.index');
                    Route::post('/nationalities', [NationalityLookupController::class, 'store'])
                        ->name('nationalities.store');
                    Route::post('/nationalities/{nationality}/update', [NationalityLookupController::class, 'update'])
                        ->name('nationalities.update');
                    Route::post('/nationalities/{nationality}/status', [NationalityLookupController::class, 'updateStatus'])
                        ->name('nationalities.status');

                    Route::get('/filming-location-lookups', [FilmingLocationLookupController::class, 'index'])
                        ->name('filming-location-lookups.index');
                    Route::post('/filming-location-lookups/governorates', [FilmingLocationLookupController::class, 'storeGovernorate'])
                        ->name('filming-location-lookups.governorates.store');
                    Route::post('/filming-location-lookups/governorates/{governorate}/update', [FilmingLocationLookupController::class, 'updateGovernorate'])
                        ->name('filming-location-lookups.governorates.update');
                    Route::post('/filming-location-lookups/governorates/{governorate}/status', [FilmingLocationLookupController::class, 'updateGovernorateStatus'])
                        ->name('filming-location-lookups.governorates.status');
                    Route::post('/filming-location-lookups/location-types', [FilmingLocationLookupController::class, 'storeLocationType'])
                        ->name('filming-location-lookups.location-types.store');
                    Route::post('/filming-location-lookups/location-types/{locationType}/update', [FilmingLocationLookupController::class, 'updateLocationType'])
                        ->name('filming-location-lookups.location-types.update');
                    Route::post('/filming-location-lookups/location-types/{locationType}/status', [FilmingLocationLookupController::class, 'updateLocationTypeStatus'])
                        ->name('filming-location-lookups.location-types.status');

                    Route::get('/work-release-lookups', [WorkAndReleaseLookupController::class, 'index'])
                        ->name('work-release-lookups.index');
                    Route::post('/work-release-lookups/work-categories', [WorkAndReleaseLookupController::class, 'storeWorkCategory'])
                        ->middleware('throttle:configuration-mutation')
                        ->name('work-release-lookups.work-categories.store');
                    Route::post('/work-release-lookups/work-categories/{workCategory}/update', [WorkAndReleaseLookupController::class, 'updateWorkCategory'])
                        ->middleware('throttle:configuration-mutation')
                        ->name('work-release-lookups.work-categories.update');
                    Route::post('/work-release-lookups/work-categories/{workCategory}/status', [WorkAndReleaseLookupController::class, 'updateWorkCategoryStatus'])
                        ->middleware('throttle:configuration-mutation')
                        ->name('work-release-lookups.work-categories.status');
                    Route::post('/work-release-lookups/release-methods', [WorkAndReleaseLookupController::class, 'storeReleaseMethod'])
                        ->middleware('throttle:configuration-mutation')
                        ->name('work-release-lookups.release-methods.store');
                    Route::post('/work-release-lookups/release-methods/{releaseMethod}/update', [WorkAndReleaseLookupController::class, 'updateReleaseMethod'])
                        ->middleware('throttle:configuration-mutation')
                        ->name('work-release-lookups.release-methods.update');
                    Route::post('/work-release-lookups/release-methods/{releaseMethod}/status', [WorkAndReleaseLookupController::class, 'updateReleaseMethodStatus'])
                        ->middleware('throttle:configuration-mutation')
                        ->name('work-release-lookups.release-methods.status');

                    Route::get('/form-lookups', [FormLookupOptionController::class, 'index'])
                        ->name('form-lookups.index');
                    Route::post('/form-lookups', [FormLookupOptionController::class, 'store'])
                        ->name('form-lookups.store');
                    Route::post('/form-lookups/{option}/update', [FormLookupOptionController::class, 'update'])
                        ->name('form-lookups.update');
                    Route::post('/form-lookups/{option}/status', [FormLookupOptionController::class, 'updateStatus'])
                        ->name('form-lookups.status');
                });

                Route::get('/approval-routing', [ApprovalRoutingRuleController::class, 'index'])
                    ->middleware('permission:settings.manage')
                    ->name('approval-routing.index');
                Route::get('/authority-escalations', [AuthorityEscalationController::class, 'index'])
                    ->middleware('permission:settings.manage')
                    ->name('authority-escalations.index');
                Route::get('/authority-escalations/report', [AuthorityEscalationController::class, 'report'])
                    ->middleware('permission:settings.manage')
                    ->name('authority-escalations.report');
                Route::get('/authority-escalations/export', [AuthorityEscalationController::class, 'export'])
                    ->middleware('permission:settings.manage')
                    ->name('authority-escalations.export');
                Route::post('/authority-escalations/{entity}/bulk-assign', [AuthorityEscalationController::class, 'bulkAssign'])
                    ->middleware('permission:applications.assign')
                    ->name('authority-escalations.bulk-assign');
                Route::post('/authority-escalations/{entity}', [AuthorityEscalationController::class, 'update'])
                    ->middleware('permission:settings.manage')
                    ->name('authority-escalations.update');
                Route::get('/approval-routing/create', [ApprovalRoutingRuleController::class, 'create'])
                    ->middleware('permission:settings.manage')
                    ->name('approval-routing.create');
                Route::get('/approval-routing/simulator', [ApprovalRoutingRuleController::class, 'simulator'])
                    ->middleware('permission:settings.manage')
                    ->name('approval-routing.simulator');
                Route::post('/approval-routing/preview', [ApprovalRoutingRuleController::class, 'preview'])
                    ->middleware('permission:settings.manage')
                    ->name('approval-routing.preview');
                Route::post('/approval-routing/bulk-status', [ApprovalRoutingRuleController::class, 'bulkUpdateStatus'])
                    ->middleware('permission:settings.manage')
                    ->name('approval-routing.bulk-status');
                Route::post('/approval-routing', [ApprovalRoutingRuleController::class, 'store'])
                    ->middleware('permission:settings.manage')
                    ->name('approval-routing.store');
                Route::get('/approval-routing/{approvalRouting}', [ApprovalRoutingRuleController::class, 'show'])
                    ->middleware('permission:settings.manage')
                    ->name('approval-routing.show');
                Route::get('/approval-routing/{approvalRouting}/edit', [ApprovalRoutingRuleController::class, 'edit'])
                    ->middleware('permission:settings.manage')
                    ->name('approval-routing.edit');
                Route::post('/approval-routing/{approvalRouting}/update', [ApprovalRoutingRuleController::class, 'update'])
                    ->middleware('permission:settings.manage')
                    ->name('approval-routing.update');
                Route::post('/approval-routing/{approvalRouting}/status', [ApprovalRoutingRuleController::class, 'updateStatus'])
                    ->middleware('permission:settings.manage')
                    ->name('approval-routing.status');
                Route::post('/approval-routing/{approvalRouting}/delete', [ApprovalRoutingRuleController::class, 'destroy'])
                    ->middleware('permission:settings.manage')
                    ->name('approval-routing.destroy');

                Route::get('/entities', [EntityManagementController::class, 'index'])
                    ->middleware('permission:entities.view')
                    ->name('entities.index');
                Route::get('/entities/create', [EntityManagementController::class, 'create'])
                    ->middleware('permission:entities.manage')
                    ->name('entities.create');
                Route::post('/entities', [EntityManagementController::class, 'store'])
                    ->middleware('permission:entities.manage')
                    ->name('entities.store');
                Route::get('/entities/{entity}', [EntityManagementController::class, 'show'])
                    ->middleware('permission:entities.view')
                    ->name('entities.show');
                Route::post('/entities/{entity}/update', [EntityManagementController::class, 'update'])
                    ->middleware('permission:entities.manage')
                    ->name('entities.update');
                Route::post('/entities/{entity}/status', [EntityManagementController::class, 'updateStatus'])
                    ->middleware('permission:entities.manage')
                    ->name('entities.status');
                Route::post('/entities/{entity}/delete', [EntityManagementController::class, 'destroy'])
                    ->middleware('permission:entities.manage')
                    ->name('entities.delete');
                Route::post('/entities/{entity}/restore', [EntityManagementController::class, 'restore'])
                    ->middleware('permission:entities.manage')
                    ->name('entities.restore');
                Route::get('/entities/{entity}/registration-document', [EntityManagementController::class, 'downloadRegistrationDocument'])
                    ->middleware('permission:entities.view')
                    ->name('entities.registration-document');
                Route::get('/entities/{entity}/registration-logo', [EntityManagementController::class, 'registrationLogo'])
                    ->middleware('permission:entities.view')
                    ->name('entities.registration-logo');
                Route::post('/entities/{entity}/registration-logo', [EntityManagementController::class, 'updateRegistrationLogo'])
                    ->middleware(['permission:entities.view', 'permission:entities.manage-logo', 'throttle:content-submission'])
                    ->name('entities.registration-logo.update');
                Route::post('/entities/{entity}/review', [EntityManagementController::class, 'review'])
                    ->middleware('permission:entities.manage')
                    ->name('entities.review');
                Route::post('/entities/{entity}/completion-note', [EntityManagementController::class, 'updateCompletionNote'])
                    ->middleware(['permission:entities.manage', 'throttle:content-submission'])
                    ->name('entities.completion-note');
                Route::post('/entities/{entity}/profile-change-requests/{requestKey}', [EntityManagementController::class, 'reviewProfileChangeRequest'])
                    ->middleware('permission:entities.manage')
                    ->name('entities.profile-change-requests.review');
                Route::post('/entities/{entity}/members', [EntityManagementController::class, 'storeMember'])
                    ->middleware('permission:entities.manage')
                    ->name('entities.members.store');
                Route::post('/entities/{entity}/members/{user}/primary', [EntityManagementController::class, 'setPrimaryMember'])
                    ->middleware('permission:entities.manage')
                    ->name('entities.members.primary');
                Route::post('/entities/{entity}/members/{user}/status', [EntityManagementController::class, 'updateMemberStatus'])
                    ->middleware('permission:entities.manage')
                    ->name('entities.members.status');
                Route::post('/entities/{entity}/members/{user}/delete', [EntityManagementController::class, 'destroyMember'])
                    ->middleware('permission:entities.manage')
                    ->name('entities.members.delete');
                Route::post('/entities/{entity}/members/{user}/roles/{role}/delete', [EntityManagementController::class, 'destroyMemberRole'])
                    ->middleware('permission:entities.manage')
                    ->name('entities.members.roles.delete');
                Route::post('/entities/{entity}/authority-delegation', [EntityManagementController::class, 'updateAuthorityDelegation'])
                    ->middleware('permission:entities.manage')
                    ->name('entities.authority-delegation.update');
                Route::post('/entities/{entity}/authority-routing', [EntityManagementController::class, 'storeAuthorityRouting'])
                    ->middleware('permission:settings.manage')
                    ->name('entities.authority-routing.store');
                Route::post('/entities/{entity}/authority-routing/{approvalRouting}/status', [EntityManagementController::class, 'updateAuthorityRoutingStatus'])
                    ->middleware('permission:settings.manage')
                    ->name('entities.authority-routing.status');
                Route::post('/entities/{entity}/authority-routing/{approvalRouting}/delete', [EntityManagementController::class, 'destroyAuthorityRouting'])
                    ->middleware('permission:settings.manage')
                    ->name('entities.authority-routing.delete');

                Route::get('/accounts', [UserManagementController::class, 'index'])
                    ->middleware('permission:users.view')
                    ->name('users.index');
                Route::get('/accounts/create', [UserManagementController::class, 'create'])
                    ->middleware('permission:users.manage')
                    ->name('users.create');
                Route::post('/accounts', [UserManagementController::class, 'store'])
                    ->middleware('permission:users.manage')
                    ->name('users.store');
                Route::get('/accounts/{user}', [UserManagementController::class, 'show'])
                    ->middleware('permission:users.view')
                    ->name('users.show');
                Route::post('/accounts/{user}/update', [UserManagementController::class, 'update'])
                    ->middleware('permission:users.manage')
                    ->name('users.update');
                Route::post('/accounts/{user}/password', [UserManagementController::class, 'updatePassword'])
                    ->middleware('permission:users.manage')
                    ->name('users.password');
                Route::post('/accounts/{user}/status', [UserManagementController::class, 'updateStatus'])
                    ->middleware('permission:users.manage')
                    ->name('users.status');
                Route::post('/accounts/{user}/delete', [UserManagementController::class, 'destroy'])
                    ->middleware('permission:users.manage')
                    ->name('users.delete');
                Route::post('/accounts/{user}/restore', [UserManagementController::class, 'restore'])
                    ->middleware('permission:users.manage')
                    ->name('users.restore');
                Route::post('/accounts/{user}/memberships', [UserManagementController::class, 'storeMembership'])
                    ->middleware('permission:users.manage')
                    ->name('users.memberships.store');
                Route::post('/accounts/{user}/memberships/{entity}/roles/{role}/delete', [UserManagementController::class, 'destroyMembershipRole'])
                    ->middleware('permission:users.manage')
                    ->name('users.memberships.roles.delete');
            });
    });
});
