<?php

namespace Tests\Feature;

use App\Models\Entity;
use App\Models\User;
use App\Notifications\RegistrationSubmittedNotification;
use App\Services\RoleAssignmentService;
use App\Support\NotificationRecipients;
use Database\Seeders\AccessControlSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Mockery;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class RegistrationNotificationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_configuration_keeps_the_bell_and_pending_pill_without_queuing_email(): void
    {
        $manager = $this->setupManager();
        $this->assertFalse(config('mail.registration_review_alerts'));
        $this->submitRegistration();
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseMissing('notification_logs', ['channel' => 'mail']);
        $this->actingAs($manager)->get(route('admin.dashboard'))->assertOk()
            ->assertSee('data-notification-count>1<', false)
            ->assertSee('data-sidebar-counter="registrations">1<', false);
    }

    public function test_only_active_rfc_managers_receive_one_alert_per_new_registration(): void
    {
        $manager = $this->setupManager();
        config(['mail.registration_review_alerts' => true]);
        $rfc = $manager->primaryEntity();
        $second = $this->staff($rfc, 'rfc_admin');
        $this->staff($rfc, 'rfc_it_support');
        $this->staff($rfc, 'rfc_reviewer');
        $this->staff($rfc, 'rfc_admin')->update(['status' => 'inactive']);
        $former = $this->staff($rfc, 'rfc_admin');
        $rfc->users()->updateExistingPivot($former->id, ['status' => 'inactive']);

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId(999);
        $this->assertEqualsCanonicalizing([$manager->id, $second->id], NotificationRecipients::registrationReviewers()->pluck('id')->all());
        $this->assertSame(999, $registrar->getPermissionsTeamId());
        $registrar->setPermissionsTeamId(null);

        $entity = $this->submitRegistration();
        $this->submitRegistration();
        $this->assertDatabaseCount('notifications', 2);
        $this->assertDatabaseCount('jobs', 2);
        foreach ([$manager, $second] as $reviewer) {
            $alert = $reviewer->unreadNotifications()->sole();
            $this->assertSame(RegistrationSubmittedNotification::class, $alert->type);
            $this->assertSame('registration_submitted', $alert->data['type_key']);
            $this->assertSame(['entity' => $entity->id], $alert->data['route_parameters']);
            $this->assertStringNotContainsString('Private school name', json_encode($alert->data));
        }
        foreach (DB::table('jobs')->pluck('payload') as $payload) {
            $this->assertStringNotContainsString('applicant@example.test', $payload);
            $this->assertStringNotContainsString('Private school name', $payload);
            $this->workOnce();
        }
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
        $this->assertEqualsCanonicalizing([$manager->email, $second->email], $messages->map(
            fn ($sent) => $sent->getOriginalMessage()->getTo()[0]->getAddress()
        )->all());
        $this->assertStringContainsString(route('admin.entities.show', $entity), $messages->first()->getOriginalMessage()->getHtmlBody());
    }

    public function test_reading_the_bell_does_not_clear_the_pending_pill_and_review_suppresses_late_mail(): void
    {
        $manager = $this->setupManager();
        config(['mail.registration_review_alerts' => true]);
        $entity = $this->submitRegistration();
        $alert = $manager->unreadNotifications()->sole();
        $this->actingAs($manager)->get(route('admin.dashboard'))->assertOk()
            ->assertSee('data-notification-count>1<', false)
            ->assertSeeText(__('app.notifications.registration_submitted_title'))
            ->assertSee('data-sidebar-counter="registrations">1<', false);
        $this->get(route('notifications.redirect', $alert))->assertRedirect(route('admin.entities.show', $entity));
        $this->get(route('admin.entities.show', $entity))->assertOk()
            ->assertDontSee('data-notification-count>1<', false)
            ->assertSee('data-sidebar-counter="registrations">1<', false);
        $this->post(route('admin.entities.review', $entity), ['decision' => 'approve'])
            ->assertRedirect(route('admin.entities.show', $entity));
        $this->get(route('admin.dashboard'))->assertOk()->assertDontSee('data-sidebar-counter="registrations"', false);
        $this->workOnce();
        $this->assertDatabaseMissing('notification_logs', ['notifiable_id' => $manager->id, 'channel' => 'mail']);
    }

    public function test_failed_mail_does_not_lose_the_alert_and_retry_rechecks_the_role(): void
    {
        $manager = $this->setupManager();
        config(['mail.registration_review_alerts' => true]);
        $mail = Mockery::mock(MailChannel::class);
        $mail->shouldReceive('send')->once()->andThrow(new RuntimeException('Simulated SMTP outage'));
        $this->app->instance(MailChannel::class, $mail);
        $entity = $this->submitRegistration();
        $this->assertDatabaseCount('jobs', 1);
        $this->workOnce();
        $this->assertDatabaseHas('notification_logs', ['channel' => 'mail', 'status' => 'failed']);
        $this->assertDatabaseCount('jobs', 1);
        app(RoleAssignmentService::class)->removeFromEntity($manager, $manager->primaryEntity(), 'rfc_admin');
        $this->travel(16)->seconds();
        $this->workOnce();
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertSame('pending_review', $entity->fresh()->status);
    }

    private function setupManager(): User
    {
        $this->refreshApplicationWithLocale('en');
        Storage::fake('local');
        $this->seed(AccessControlSeeder::class);

        return User::where('email', 'ref@ref.test')->firstOrFail();
    }

    private function staff(Entity $rfc, string $role): User
    {
        $user = User::factory()->create(['registration_type' => 'staff', 'status' => 'active']);
        $rfc->users()->attach($user, ['status' => 'active', 'is_primary' => true]);
        app(RoleAssignmentService::class)->assignToEntity($user, $rfc, $role);

        return $user;
    }

    private function submitRegistration(): Entity
    {
        $this->post(route('register.store'), [
            'registration_type' => 'school',
            'entity_name' => 'Private school name',
            'registration_number' => 'SCH-REG-1122',
            'email' => 'applicant@example.test',
            'phone' => '0790000012',
            'address' => 'Amman',
            'registration_document' => $this->fakePdf('license.pdf'),
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ])->assertRedirect(route('register.submitted'));

        return Entity::where('registration_no', 'SCH-REG-1122')->sole();
    }

    private function workOnce(): void
    {
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0])->assertSuccessful();
    }
}
