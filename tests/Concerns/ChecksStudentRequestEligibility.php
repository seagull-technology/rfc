<?php

namespace Tests\Concerns;

use App\Models\Group;
use Database\Seeders\AccessControlSeeder;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

trait ChecksStudentRequestEligibility
{
    /** @return array{string, class-string, array} */
    abstract protected function studentRequestFixture(): array;

    private function fakeLastSemester(): ResponseSequence
    {
        $host = 'api-gateway.g2b.gsb.gov.jo';
        $url = "https://{$host}:9443";
        $path = '/porg-gsb/g2b-catalog/api/LastSemester';
        config([
            'security.outbound_http.allowed_hosts' => [$host],
            'services.gsb.enabled' => true,
            'services.gsb.client_id' => 'test',
            'services.gsb.client_secret' => 'test',
            'services.gsb.services.mohe_undergraduate_students.enabled' => true,
            'services.gsb.services.mohe_undergraduate_students.base_url' => $url,
            'services.gsb.services.mohe_undergraduate_students.path' => $path,
        ]);
        Http::preventStrayRequests();

        return Http::fakeSequence($url.$path);
    }

    private function semesterRecord(string $status): array
    {
        return ['data' => [['STUDENT_NAME' => 'Test Student', 'BIRTH_DATE' => '1998-10-03', 'student_status' => $status]]];
    }

    private function studentRequestContext(string $locale = 'en'): array
    {
        $this->refreshApplicationWithLocale($locale);
        $this->seed(AccessControlSeeder::class);
        Storage::fake('local');
        $identity = ['registration_type' => 'student', 'national_id' => '9988776611'];
        [$user] = $this->createApplicantContext($identity, $identity + [
            'group_id' => Group::where('code', 'individuals')->firstOrFail()->getKey(),
            'registration_no' => null,
            'metadata' => ['address' => 'Amman', 'birth_date' => '1998-10-03', 'student_status' => 'منتظم'],
        ]);
        $this->actingAs($user);

        return $this->studentRequestFixture();
    }

    public function test_graduates_are_stopped_before_the_form_and_on_direct_draft_posts(): void
    {
        [$routes, $model, $payload] = $this->studentRequestContext('ar');
        Cache::put('gsb:mohe_undergraduate:last_semester:9988776611:1998-10-03', [
            'ok' => true, 'data' => ['student_status' => 'منتظم'],
        ], 600);
        $this->fakeLastSemester()->push($this->semesterRecord('خريج'))->push($this->semesterRecord('خريج'));
        $error = ['student_eligibility' => __('app.auth.student_request_ineligible')];
        $this->get(route($routes.'.create'))->assertRedirect(route($routes.'.index'))->assertSessionHasErrors($error);
        $this->get(route($routes.'.index'))->assertOk()->assertSeeText('لست على مقاعد الدراسة');
        $this->post(route($routes.'.store'), $payload + ['national_id' => '1234567890', 'student_status' => 'منتظم'])
            ->assertRedirect(route($routes.'.index'))->assertSessionHasErrors($error);
        $this->assertSame(0, $model::count());
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && $request->data() === ['nationalNo' => '9988776611', 'birthDate' => '1998-10-03']);
    }

    public function test_student_first_submission_is_rechecked_and_existing_requests_remain_accessible(): void
    {
        [$routes, $model, $payload] = $this->studentRequestContext();
        $this->fakeLastSemester()
            ->push($this->semesterRecord('منتظم'))
            ->push($this->semesterRecord('خريج'))
            ->pushStatus(503)->pushStatus(503)
            ->push($this->semesterRecord('على مقاعد الدراسة'));

        $this->get(route($routes.'.create'))->assertOk();
        $this->post(route($routes.'.store'), $payload)->assertSessionHasNoErrors();
        Http::assertSentCount(1);
        $record = $model::sole();
        $show = route($routes.'.show', $record);
        $submit = route($routes.'.submit', $record);
        $this->post($submit)->assertRedirect($show)
            ->assertSessionHasErrors(['student_eligibility' => __('app.auth.student_request_ineligible')]);
        $this->assertSame('draft', $record->fresh()->status);
        $this->post($submit)->assertRedirect($show)
            ->assertSessionHasErrors(['student_eligibility' => __('app.auth.student_request_unavailable')]);
        $this->get($show)->assertOk()->assertSeeText(__('app.auth.student_request_unavailable'));
        $this->assertSame('draft', $record->fresh()->status);
        $this->assertNull($record->fresh()->submitted_at);
        $this->post($submit)->assertRedirect($show)->assertSessionHasNoErrors();
        $this->assertSame('submitted', $record->fresh()->status);
        Http::assertSentCount(5);

        config(['services.gsb.services.mohe_undergraduate_students.enabled' => false]);
        $this->get(route($routes.'.create'))->assertSessionHasErrors(['student_eligibility']);
        $this->get($show)->assertOk();
        $record->refresh()->update(['status' => 'needs_clarification', 'current_stage' => 'clarification']);
        $this->get(route($routes.'.edit', $record))->assertOk();
        $this->post($submit)->assertRedirect($show)->assertSessionHasNoErrors();
        $this->assertSame('submitted', $record->fresh()->status);
        $this->post(route($routes.'.correspondence.store', $record), [
            'subject' => 'Update', 'message' => 'Here is the requested update.',
        ])->assertRedirect($show)->assertSessionHasNoErrors();
        Http::assertSentCount(5);
    }

    public function test_unconfirmed_student_identity_and_outages_do_not_open_a_new_request(): void
    {
        [$routes] = $this->studentRequestContext();
        $this->fakeLastSemester()
            ->push(['data' => []])
            ->push(['data' => [['STUDENT_NAME' => 'Test Student', 'BIRTH_DATE' => '1998-10-04', 'student_status' => 'منتظم']]])
            ->push($this->semesterRecord(''))
            ->pushStatus(503)->pushStatus(503);
        foreach (['unconfirmed', 'unconfirmed', 'unavailable', 'unavailable'] as $reason) {
            $this->get(route($routes.'.create'))->assertRedirect(route($routes.'.index'))
                ->assertSessionHasErrors(['student_eligibility' => __('app.auth.student_request_'.$reason)]);
        }
        Http::assertSentCount(5);
    }

    public function test_incomplete_student_profiles_cannot_supply_another_identity_to_open_the_form(): void
    {
        [$routes] = $this->studentRequestContext();
        $this->fakeLastSemester();
        $student = auth()->user();
        $student->primaryEntity()->update(['metadata' => []]);
        $this->actingAs($student->fresh())->get(route($routes.'.create', ['birth_date' => '1998-10-03']))
            ->assertRedirect(route($routes.'.index'))
            ->assertSessionHasErrors(['student_eligibility' => __('app.auth.student_request_identity')]);
        Http::assertNothingSent();
    }

    public function test_organization_requests_do_not_require_student_verification(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);
        Storage::fake('local');
        [$user] = $this->createApplicantContext();
        [$routes, $model, $payload] = $this->studentRequestFixture();
        $this->fakeLastSemester();
        $this->actingAs($user)->get(route($routes.'.create'))->assertOk();
        $this->post(route($routes.'.store'), $payload)->assertSessionHasNoErrors();
        $record = $model::sole();
        $this->post(route($routes.'.submit', $record))->assertSessionHasNoErrors();
        $this->assertSame('submitted', $record->fresh()->status);
        Http::assertNothingSent();
    }
}
