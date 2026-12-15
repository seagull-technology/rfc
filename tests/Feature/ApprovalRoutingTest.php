<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\ApplicationAuthorityApproval;
use App\Models\ApprovalRoutingRule;
use App\Models\ApprovalRoutingRuleAudit;
use App\Models\Entity;
use App\Models\FormLookupOption;
use App\Models\Group;
use App\Models\User;
use App\Services\ApplicationAuthorityApprovalSyncService;
use App\Services\ApprovalRoutingService;
use App\Services\AuthorityApprovalNotificationService;
use App\Services\RfcRoutingInstaller;
use App\Support\ApplicationWorkflowRegistry;
use Database\Seeders\AccessControlSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Fixtures\AmmanGovernor;
use Tests\TestCase;

class ApprovalRoutingTest extends TestCase
{
    use RefreshDatabase;

    private function installRfcRules(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);
        $this->artisan('rfc:prepare-local-routing --apply')->assertSuccessful();
    }

    public function test_reviewed_routing_switch_checks_for_concurrent_edits_and_preserves_rule_history(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);
        $active = ApprovalRoutingRule::where('is_active', true)->orderBy('id')->get();
        $installer = app(RfcRoutingInstaller::class);
        $fingerprint = hash('sha256', $active->map->getAttributes()->toJson());
        $first = $active->first();
        $first->update(['priority' => 456]);

        try {
            $installer->replaceReviewedRules($fingerprint);
            $this->fail('A stale snapshot must not replace current rules.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('changed since review', $exception->getMessage());
        }

        $this->assertTrue($first->fresh()->is_active);
        $reviewed = ApprovalRoutingRule::where('is_active', true)->orderBy('id')->get();
        $result = $installer->replaceReviewedRules(hash('sha256', $reviewed->map->getAttributes()->toJson()));
        $this->assertSame(['created' => 32, 'retired' => $reviewed->count()], $result);
        $this->assertSame(30, ApprovalRoutingRule::where('is_active', true)->where('request_type', 'application')->count());
        $this->assertSame(2, ApprovalRoutingRule::where('is_active', true)->where('request_type', 'scouting')->count());
        $this->assertSame($reviewed->count(), ApprovalRoutingRule::whereKey($reviewed->modelKeys())->where('is_active', false)->count());
        $this->assertSame('deactivated', $first->audits()->latest('id')->firstOrFail()->action);
    }

    public function test_local_rfc_installation_is_repeatable_and_preserves_custom_rules(): void
    {
        $this->installRfcRules();
        $this->assertSame(35, ApprovalRoutingRule::where('is_active', true)->count());
        foreach (['dams', 'valleys', 'reserves', 'archaeological_sites'] as $type) {
            $this->assertSame(12, \App\Models\FilmingLocationType::where('code', $type)->sole()->governorates()->count());
        }
        $this->assertSame(2, ApprovalRoutingRule::where('request_type', 'scouting')->count());
        $this->assertSame(32, Entity::whereHas('group', fn ($query) => $query->where('code', 'authorities'))->count());
        $rule = ApprovalRoutingRule::where('approval_code', 'education')->firstOrFail();
        $rule->update(['priority' => 37, 'is_active' => false]);
        $before = ApprovalRoutingRuleAudit::count();
        $this->artisan('rfc:prepare-local-routing --apply')->assertSuccessful();
        $this->assertFalse($rule->fresh()->is_active);
        $this->assertSame(37, $rule->fresh()->priority);
        $this->assertSame($before, ApprovalRoutingRuleAudit::count());
        $admin = User::where('email', 'superadmin@rfc.local')->firstOrFail();
        $this->actingAs($admin)->get(route('admin.approval-routing.index'))->assertOk()
            ->assertSeeText('Governor of Amman')->assertDontSeeText('app.applications.required_approval_options.');
        $this->get(route('admin.approval-routing.index', ['cleanup' => 'unused']))->assertOk()
            ->assertViewHas('rules', fn ($rules) => $rules->every(fn ($item) => $item->tracksApprovals()));
        $this->get(route('admin.approval-routing.edit', $rule))->assertOk()
            ->assertSee('site_municipality')->assertSee('all_productions');
        foreach (ApprovalRoutingRule::where('is_active', true)->get() as $entry) {
            foreach (['en', 'ar'] as $locale) {
                $this->assertTrue(\Illuminate\Support\Facades\Lang::hasForLocale('app.applications.required_approval_options.'.$entry->approval_code, $locale));
            }
        }
    }

    public function test_rfc_scoped_sites_private_locations_and_overlapping_recipients(): void
    {
        $this->installRfcRules();
        $routing = app(ApprovalRoutingService::class);
        $cases = [
            ['amman', 'private_location', [], ['capital_governor']],
            ['amman', 'public_locations', ['municipality'], ['capital_governor', 'municipalities']],
            ['aqaba', 'private_location', [], []],
            ['aqaba', 'private_location', ['wadi_rum'], ['aqaba_zone']],
            ['aqaba', 'public_locations', ['aqaba_city', 'port_operations'], ['aqaba_zone', 'port_operations']],
            ['aqaba', 'public_locations', ['port_development', 'aqaba_development'], ['port_development', 'aqaba_development']],
            ['maan', 'petra', ['petra_region'], ['petra_region']],
            ['irbid', 'archaeological_sites', ['heritage_revival'], ['heritage', 'heritage_revival']],
            ['irbid', 'archaeological_sites', [], ['heritage']],
            ['irbid', 'religious_sites', [], []],
            ['irbid', 'religious_sites', ['awqaf'], ['awqaf']],
            ['irbid', 'railway', ['hejaz'], ['hejaz']],
            ['irbid', 'public_locations', ['works', 'culture', 'youth'], ['works', 'culture', 'youth']],
            ['irbid', 'dams', ['water'], ['jordan_valley', 'water']],
            ['irbid', 'valleys', [], ['jordan_valley']],
            ['irbid', 'border_areas', [], ['military_border']],
            ['irbid', 'government_schools', [], ['education']],
            ['irbid', 'private_schools', [], []],
            ['irbid', 'government_universities', [], ['higher_education']],
            ['irbid', 'private_universities', [], []],
            ['irbid', 'government_hospitals', [], ['health']],
            ['irbid', 'courts', [], ['justice']],
            ['irbid', 'palestinian_refugee_camps', [], ['palestinian_affairs']],
            ['mafraq', 'syrian_refugee_camps', [], ['interior']],
            ['irbid', 'reserves', [], ['conservation']],
            ['irbid', 'public_locations', ['conservation'], ['conservation']],
            ['irbid', 'youth_centers', [], ['youth']],
        ];
        foreach ($cases as [$area, $type, $scopes, $expected]) {
            $record = new Application(['metadata' => ['annex' => ['filming_locations' => [
                ['governorate' => $area, 'location_type' => $type, 'site_scopes' => $scopes],
            ]]]]);
            $this->assertEqualsCanonicalizing([...$expected, 'information_only'], $routing->letterRoutes($record)->pluck('approval_code')->all(), $type);
            $this->assertEqualsCanonicalizing($expected, $routing->routesForApplication($record)->pluck('approval_code')->all(), $type);
        }
        $mixed = new Application(['metadata' => ['annex' => ['filming_locations' => [
            ['governorate' => 'amman', 'location_type' => 'private_location'],
            ['governorate' => 'irbid', 'location_type' => 'government_schools', 'site_scopes' => ['municipality']],
        ]]]]);
        $this->assertFalse($routing->matchesConditions(['governorates' => ['amman'], 'annex_flags' => ['location_type_government_schools']], $mixed));
        $this->assertEqualsCanonicalizing(['information_only', 'capital_governor', 'education'], $routing->letterRoutes($mixed)->pluck('approval_code')->all());
    }

    public function test_rfc_equipment_security_and_nonblocking_information_priority(): void
    {
        $this->installRfcRules();
        $routing = app(ApprovalRoutingService::class);
        $notice = ApprovalRoutingRule::where('approval_code', 'information_only')->firstOrFail();
        $notice->update(['priority' => 1]);
        foreach (['walkies', 'wireless_equipment', 'camera_equipment'] as $category) {
            $application = new Application(['metadata' => ['annex' => [
                'imported_equipment' => [['classification' => $category, 'shipping_method' => 'shipping']],
            ]]]);
            $this->assertEqualsCanonicalizing(['information_only', 'telecom', 'customs'], $routing->letterRoutes($application)->pluck('approval_code')->all());
        }
        $luggage = new Application(['metadata' => ['annex' => ['imported_equipment' => [['classification' => 'chemicals', 'shipping_method' => 'luggage']]]]]);
        $this->assertEqualsCanonicalizing(['information_only', 'food_drug'], $routing->letterRoutes($luggage)->pluck('approval_code')->all());
        $this->assertContains('luggage', $routing->reviewReminders($luggage));
        foreach ([
            ['filming_locations' => [['special_requirements' => ['road_closures']]]],
            ['location_support_requirements' => [['authority' => 'public-security-directorate', 'requirement' => 'police_presence']]],
            ['public_security_support' => [['requirement' => 'test']]],
        ] as $annex) {
            $record = new Application(['metadata' => compact('annex')]);
            $this->assertEqualsCanonicalizing(['public_security', 'interior'], $routing->letterRoutes($record)->pluck('approval_code')->all());
        }
    }

    public function test_current_equipment_forms_and_site_scopes_round_trip_and_trigger_the_correct_letters(): void
    {
        $this->installRfcRules();
        \Illuminate\Support\Facades\Storage::fake('local');
        [$user] = $this->createApplicantContext();
        $this->actingAs($user)->get(route('applications.create'))->assertOk()
            ->assertSee('site_scopes')->assertSee('foreign_crew_luggage');
        $site = [
            'governorate' => 'aqaba', 'location_type' => 'public_locations', 'location_name' => 'Test location',
            'address' => 'Test address', 'nature' => 'Outdoor', 'start_date' => now()->addDays(15)->toDateString(),
            'end_date' => now()->addDays(16)->toDateString(),
        ];
        $this->post(route('applications.store'), $this->applicationPayload([
            'filming_locations' => [$site + ['site_scopes' => ['municipality']]],
        ]))->assertSessionHasErrors('filming_locations.0.site_scopes.0');
        $this->post(route('applications.store'), $this->applicationPayload([
            'filming_locations' => [$site + ['site_scopes' => ['wadi_rum', 'conservation']]],
            'imported_equipment' => ['shipping_0' => [
                'transport_group' => 'shipping', 'classification' => 'wireless_equipment', 'shipping_company_name' => 'Local Freight',
                'invoice_number' => '1001', 'customs_center' => 'aqaba_seaport', 'arrival_date' => now()->addDays(10)->toDateString(),
                'attachment' => $this->fakePdf('invoice.pdf'),
            ]],
            'shipping_equipment_acknowledged' => '1',
        ]))->assertSessionHasNoErrors();
        $record = Application::where('project_name', 'Desert Dreams')->sole();
        $this->assertSame(['wadi_rum', 'conservation'], data_get($record->metadata, 'annex.filming_locations.0.site_scopes'));
        $this->assertSame('wireless_equipment', data_get($record->metadata, 'annex.imported_equipment.0.classification'));
        $this->assertEqualsCanonicalizing(['information_only', 'aqaba_zone', 'conservation', 'telecom', 'customs'],
            app(ApprovalRoutingService::class)->letterRoutes($record)->pluck('approval_code')->all());
        $this->get(route('applications.edit', $record))->assertOk()->assertSee('value="wadi_rum"', false);
    }

    public function test_carried_equipment_requires_an_explicit_foreign_crew_answer_for_customs(): void
    {
        $this->installRfcRules();
        $routing = app(ApprovalRoutingService::class);
        foreach ([['traveler', 'yes', true], ['traveler', 'no', false], ['traveler', null, false], ['shipping', null, true]] as [$group, $answer, $expected]) {
            $record = new Application(['project_nationality' => 'international', 'metadata' => ['annex' => [
                'foreign_crew_luggage' => $answer,
                'imported_equipment' => [['transport_group' => $group, 'item' => 'Example'], ['transport_group' => 'shipping']],
            ]]]);
            $this->assertSame($expected, $routing->letterRoutes($record)->contains('approval_code', 'customs'));
        }
    }

    private function approvedRfcExample(string $area = 'irbid'): Application
    {
        [$applicant, $entity] = $this->createApplicantContext();
        $admin = User::where('email', 'superadmin@rfc.local')->firstOrFail();
        $record = Application::create([
            'code' => 'REQ-NOTICE', 'entity_id' => $entity->id, 'submitted_by_user_id' => $applicant->id,
            'project_name' => 'Local notice example', 'project_nationality' => 'jordanian', 'work_category' => 'feature_film',
            'release_method' => 'cinema', 'planned_start_date' => now(), 'planned_end_date' => now()->addDay(),
            'project_summary' => 'Local example', 'status' => 'submitted', 'current_stage' => 'rfc_review',
            'metadata' => ['annex' => ['filming_locations' => [['governorate' => $area, 'location_type' => 'private_location']]]],
        ]);
        $this->actingAs($admin)->post(route('admin.applications.review', $record), ['decision' => 'accepted'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->get(route('admin.applications.show', $record))->assertOk()->assertSeeText(__('rfc_routing.notice'));

        return $record->fresh();
    }

    public function test_issued_notice_has_a_private_inbox_without_pending_approvals_or_full_request_access(): void
    {
        $this->installRfcRules();
        [$recipient] = $this->createAuthorityContextForEntity('public-security-directorate');
        [$other] = $this->createAuthorityContextForEntity('jordan-customs');
        $record = $this->approvedRfcExample();
        $notice = $record->officialLetters()->where('recipient_type', 'notice')->sole();
        $this->assertFalse($record->canBeFinallyDecided());
        $this->assertSame([], data_get($record->metadata, 'requirements.required_approvals'));
        $url = route('admin.applications.official-letters.send', [$record, $notice]);
        $this->post($url)->assertSessionHasNoErrors();
        $this->post($url)->assertSessionHasNoErrors();
        $this->assertTrue($record->fresh()->canBeFinallyDecided());
        $this->assertSame(0, $record->authorityApprovals()->count());
        $this->assertSame(1, $recipient->notifications()->where('type', \App\Notifications\AuthorityNotice::class)->count());
        $this->actingAs($recipient)->get(route('authority.applications.index'))->assertOk()->assertSeeText($notice->serial_number);
        $this->get(route('authority.applications.show', $record))->assertNotFound();
        $this->actingAs($other)->get(route('authority.applications.index'))->assertOk()->assertDontSeeText($notice->serial_number);
    }

    public function test_notice_cannot_bypass_governor_approval_or_be_sent_without_an_authorised_recipient(): void
    {
        $this->installRfcRules();
        $record = $this->approvedRfcExample('amman');
        $letter = $record->officialLetters()->where('recipient_type', 'notice')->sole();
        $url = route('admin.applications.official-letters.send', [$record, $letter]);
        $this->post($url)->assertSessionHasErrors('official_letters');
        $this->assertSame('draft', $letter->fresh()->status);
        $this->createAuthorityContextForEntity('public-security-directorate');
        $this->post($url)->assertSessionHasNoErrors();
        $this->assertFalse($record->fresh()->canBeFinallyDecided());
        $authority = $record->officialLetters()->where('recipient_type', 'authority')->sole();
        $this->assertSame('amman-governor', $authority->targetEntity->code);
        $this->post(route('admin.applications.official-letters.send', [$record, $authority]))->assertSessionHasNoErrors();
        $this->assertSame('pending', $record->authorityApprovals()->sole()->status);
        $this->assertFalse($record->fresh()->canBeFinallyDecided());
    }

    public function test_revised_annex_replaces_a_notice_draft_with_an_approval_without_sending_the_stale_draft(): void
    {
        $this->installRfcRules();
        $record = $this->approvedRfcExample();
        $notice = $record->officialLetters()->where('recipient_type', 'notice')->sole();
        $annex = data_get($record->metadata, 'annex');
        $annex['filming_locations'][0]['special_requirements'] = ['road_closures'];
        $submission = $record->annexSubmissions()->create([
            'submitted_by_user_id' => $record->submitted_by_user_id, 'status' => 'submitted',
            'payload' => $annex, 'previous_payload' => data_get($record->metadata, 'annex'), 'submitted_at' => now(),
        ]);
        $this->post(route('admin.applications.annex-submissions.review', [$record, $submission]), [
            'decision' => 'approved',
        ])->assertSessionHasNoErrors();
        $this->assertTrue($record->fresh()->excludesLetter($notice));
        $this->post(route('admin.applications.official-letters.send', [$record, $notice]))->assertStatus(409);
        $replacement = $record->officialLetters()->where('target_entity_id', $notice->target_entity_id)
            ->where('recipient_type', 'authority')->sole();
        $this->assertNotSame($notice->serial_number, $replacement->serial_number);
        $this->assertStringContainsString('بالموافقة', $replacement->body);
        $this->get(route('admin.applications.show', $record))->assertOk()->assertSeeText(__('rfc_routing.unsent'));
        $this->post(route('admin.applications.official-letters.send', [$record, $replacement]))->assertSessionHasNoErrors();
        $this->assertSame('public_security', $record->authorityApprovals()->sole()->authority_code);
        $this->assertFalse($record->fresh()->canBeFinallyDecided());
    }

    public function test_mixed_routing_checks_every_selected_authority_and_notice_and_keeps_manual_codes_distinct(): void
    {
        $this->installRfcRules();
        $this->createAuthorityContextForEntity('public-security-directorate');
        $record = $this->approvedRfcExample('amman');
        $governor = $record->officialLetters()->where('recipient_type', 'authority')->sole();
        $this->post(route('admin.applications.official-letters.send', [$record, $governor]))->assertSessionHasNoErrors();
        $record->authorityApprovals()->sole()->update(['status' => 'approved']);
        $this->assertFalse($record->fresh()->canBeFinallyDecided());
        $notice = $record->officialLetters()->where('recipient_type', 'notice')->sole();
        $this->post(route('admin.applications.official-letters.send', [$record, $notice]))->assertSessionHasNoErrors();
        $this->assertTrue($record->fresh()->canBeFinallyDecided());

        foreach (\App\Support\RfcRouting::REVIEW_ONLY as $entity => $code) {
            $id = Entity::where('code', $entity)->sole()->id;
            $this->post(route('admin.applications.official-letters.recipients', $record), [
                'entity_id' => $id, 'choice' => 'include', 'reason' => 'Item confirmed by RFC',
            ])->assertSessionHasNoErrors();
            $this->assertContains($code, data_get($record->fresh()->metadata, 'requirements.required_approvals'));
            $this->assertFalse($record->fresh()->canBeFinallyDecided());
            $letter = $record->officialLetters()->where('target_entity_id', $id)->sole();
            $this->post(route('admin.applications.official-letters.send', [$record, $letter]))->assertSessionHasNoErrors();
            $approval = $record->authorityApprovals()->where('entity_id', $id)->sole();
            $this->assertSame($code, $approval->authority_code);
            $approval->update(['status' => 'approved']);
            $this->assertTrue($record->fresh()->canBeFinallyDecided());
        }
    }

    public function test_scouting_uses_only_its_own_rules_and_previews_the_correct_request_type(): void
    {
        $this->installRfcRules();
        [$applicant, $entity] = $this->createApplicantContext();
        $record = \App\Models\ScoutingRequest::create([
            'code' => 'SCOUT-ROUTING', 'submitted_by_user_id' => $applicant->id, 'entity_id' => $entity->id,
            'project_name' => 'Test scouting request', 'status' => 'submitted', 'project_nationality' => 'jordanian',
            'metadata' => ['locations' => [
                ['governorate' => 'irbid', 'location_type' => 'border_areas'],
                ['governorate' => 'irbid', 'location_type' => 'dams'],
                ['governorate' => 'irbid', 'location_type' => 'valleys'],
                ['governorate' => 'amman', 'location_type' => 'government_schools'],
            ]],
        ]);
        $routing = app(ApprovalRoutingService::class);
        $this->assertEqualsCanonicalizing(['jordan-valley-authority', 'military-media-directorate'], $routing->scoutingRoutes($record)->pluck('entity.code')->all());
        $admin = User::where('email', 'superadmin@rfc.local')->firstOrFail();
        $this->actingAs($admin)->get(route('admin.scouting-requests.show', $record))->assertOk()->assertSeeText(__('rfc_routing.scout_targets'));
        $this->postJson(route('admin.approval-routing.preview'), [
            'request_type' => 'scouting', 'conditions' => ['annex_flags' => ['location_type_dams']], 'approval_code' => 'jordan_valley',
        ])->assertOk()->assertSee('SCOUT-ROUTING');
        $url = route('admin.scouting-requests.review', $record);
        $this->post($url, ['decision' => 'approved', 'authority_references' => [99999 => 'X']])
            ->assertSessionHasErrors('authority_references');
        $this->assertSame('submitted', $record->fresh()->status);
        $id = Entity::where('code', 'jordan-valley-authority')->sole()->id;
        $this->post($url, ['decision' => 'under_review', 'authority_references' => [$id => 'JVA-LOCAL-1']])
            ->assertSessionHasNoErrors();
        $this->assertNull($record->fresh()->review_note);
        $this->get(route('admin.scouting-requests.show', $record))->assertOk()->assertSeeText('JVA-LOCAL-1');
        $this->actingAs($applicant)->get(route('scouting-requests.show', $record))->assertOk()->assertDontSee('JVA-LOCAL-1');
    }

    public function test_general_forms_cannot_trigger_school_letters_and_the_mode_is_not_a_trigger(): void
    {
        $routing = app(ApprovalRoutingService::class);
        $location = ['governorate' => 'amman', 'location_type' => 'public_locations'];
        $annex = ['cast_crew' => [['name' => 'Crew']], 'work_content_summary' => ['confirmed' => true]];
        $request = new Application(['metadata' => ['annex' => $annex + ['filming_locations' => [$location]]]]);
        $school = ['annex_flags' => ['cast_crew', 'work_content_confirmed', 'location_type_schools']];
        $this->assertFalse($routing->matchesConditions($school, $request));
        $this->assertFalse($routing->matchesConditions(['annex_match' => ['all']], $request));
        $this->assertTrue($routing->matchesConditions(['annex_flags' => ['filming_locations'], 'governorates' => ['amman']], $request));
        $this->assertFalse($routing->matchesConditions(['annex_flags' => ['filming_locations'], 'governorates' => ['aqaba']], $request));
        $location['location_type'] = 'schools';
        $request->metadata = ['annex' => ['filming_locations' => [$location]]];
        $this->assertTrue($routing->matchesConditions($school, $request));
        $school['annex_match'] = ['all'];
        $this->assertFalse($routing->matchesConditions($school, $request));
        $request->metadata = ['annex' => $annex + ['filming_locations' => [$location]]];
        $this->assertTrue($routing->matchesConditions($school, $request));
    }

    public function test_approval_summary_lists_each_saved_recipient_even_when_rules_share_one_code(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);
        $amman = Entity::where('code', 'greater-amman-municipality')->firstOrFail();
        $request = new Application(['metadata' => ['requirements' => ['required_approvals' => ['public_security']]]]);
        $this->assertSame(__('app.applications.required_approval_options.public_security'), $request->requiredApprovalSummary());
        $request->metadata = app(ApprovalRoutingService::class)->withLetterTargets([], collect([
            ['approval_code' => 'public_security', 'target_entity_name' => 'PSD'],
            ['approval_code' => 'public_security', 'target_entity_id' => $amman->id, 'target_entity_name' => 'Old name'],
            ['approval_code' => 'manual__123', 'target_entity_name' => 'Extra authority'],
        ]));
        $this->assertSame('PSD, '.$amman->displayName().', Extra authority', $request->requiredApprovalSummary());
        app()->setLocale('ar');
        $this->assertSame('PSD، '.$amman->displayName().'، Extra authority', $request->requiredApprovalSummary());
        $request->metadata = app(ApprovalRoutingService::class)->withLetterTargets($request->metadata, collect());
        $this->assertSame(__('app.applications.no_required_approvals'), $request->requiredApprovalSummary());
    }

    public function test_and_mode_persists_and_is_visible_in_editor_and_index(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);
        $admin = User::where('email', 'superadmin@rfc.local')->firstOrFail();
        $rule = [
            'name' => 'Require both forms', 'request_type' => 'application', 'priority' => 7, 'is_active' => 1,
            'target_entity_id' => Entity::where('code', 'greater-amman-municipality')->firstOrFail()->id,
            'approval_code' => 'municipalities',
            'conditions' => ['annex_match' => 'all', 'annex_flags' => ['cast_crew', 'governmental_scenes']],
        ];
        $this->actingAs($admin)->post(route('admin.approval-routing.store'), $rule)->assertSessionHasNoErrors();
        $saved = ApprovalRoutingRule::where('name', $rule['name'])->firstOrFail();
        $this->assertSame(['all'], $saved->conditions['annex_match']);
        $this->get(route('admin.approval-routing.edit', $saved))->assertOk()->assertSee('value="all" selected', false);
        $this->get(route('admin.approval-routing.index'))->assertOk()->assertSeeText(__('app.routing.all'));
        $rule['conditions']['annex_match'] = 'any';
        $this->post(route('admin.approval-routing.store'), $rule)->assertSessionHasNoErrors();
        $this->assertSame(['governmental_scenes'], ApprovalRoutingRule::latest('id')->first()->conditions['annex_flags']);
    }

    public function test_rfc_can_exclude_restore_and_add_recipients_without_sending_or_losing_edits(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);
        [$applicant, $entity] = $this->createApplicantContext();
        $admin = User::where('email', 'superadmin@rfc.local')->firstOrFail();
        $authority = Entity::where('code', 'greater-amman-municipality')->firstOrFail();
        $extra = Entity::where('code', 'jordan-customs')->firstOrFail();
        $application = Application::create([
            'code' => 'REQ-ROUTE-DRAFT', 'entity_id' => $entity->id, 'submitted_by_user_id' => $applicant->id,
            'project_name' => 'Draft routing', 'project_nationality' => 'jordanian', 'work_category' => 'feature_film',
            'release_method' => 'cinema', 'planned_start_date' => now(), 'planned_end_date' => now()->addDay(),
            'project_summary' => 'Routing test', 'status' => 'under_review', 'current_stage' => 'rfc_facilitation',
            'metadata' => ['rfc_decision' => ['status' => 'accepted', 'official_books_prepared_at' => now()->toISOString()],
                'annex' => ['filming_locations' => [['governorate' => 'amman', 'location_type' => 'public_locations']]]],
        ]);
        ApprovalRoutingRule::create([
            'request_type' => 'application', 'approval_code' => 'municipalities', 'priority' => 1, 'is_active' => true,
            'target_entity_id' => $authority->id, 'name' => 'Local routing',
            'conditions' => ['governorates' => ['amman'], 'annex_flags' => ['filming_locations']],
        ]);
        $url = route('admin.applications.official-letters.recipients', $application);
        $detail = route('admin.applications.show', $application);
        $include = ['choice' => 'include', 'entity_id' => $authority->id, 'reason' => 'Location review'];
        $exclude = array_merge($include, ['choice' => 'exclude']);
        $this->actingAs($applicant)->post($url, $include)->assertForbidden();
        $this->actingAs($admin)->post($url, array_merge($include, ['entity_id' => $entity->id]))->assertNotFound();
        $this->post($url, $include)->assertRedirect($detail);
        $letter = $application->officialLetters()->sole();
        $letter->update(['body' => 'Preserve this wording.']);
        $this->get($detail)->assertOk()->assertSeeText(__('app.routing.manage'))->assertSeeText('Amman');
        $this->post($url, $exclude)->assertRedirect($detail);
        $this->get($detail)->assertOk()->assertDontSee('Preserve this wording.');
        $this->post(route('admin.applications.official-letters.send', [$application, $letter]))->assertStatus(409);
        $this->get(route('admin.applications.official-letters.print', [$application, $letter]))->assertStatus(409);
        $this->assertTrue($application->refresh()->excludesLetter($letter));
        $this->post($url, $include)->assertRedirect($detail);
        $this->get(route('admin.approval-routing.simulator', ['application_id' => $application->id]))
            ->assertOk()->assertSee('draft[conditions][annex_match]', false);
        $this->assertSame($letter->serial_number, $application->officialLetters()->sole()->serial_number);
        $this->assertSame('Preserve this wording.', $letter->fresh()->body);
        $this->post($url, array_merge($include, ['entity_id' => $extra->id]))->assertRedirect($detail);
        $this->assertCount(2, $application->officialLetters()->where('status', 'draft')->get());
        $this->assertCount(0, $application->authorityApprovals);
        $this->assertCount(4, $application->statusHistory);
        $this->get($detail)->assertOk()->assertSeeText(__('app.routing.manual'));
        $this->post(route('admin.applications.official-letters.send', [$application, $letter]))->assertRedirect($detail);
        $this->post($url, $exclude)->assertStatus(409);
        $this->assertSame('issued', $letter->refresh()->status);
    }

    public function test_super_admin_can_create_approval_routing_rule_from_admin_panel(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $targetEntity = Entity::query()->where('code', 'greater-amman-municipality')->firstOrFail();

        $response = $this->actingAs($admin)->post(route('admin.approval-routing.store'), [
            'name' => 'Public security to GAM',
            'request_type' => 'application',
            'approval_code' => 'public_security',
            'target_entity_id' => $targetEntity->getKey(),
            'priority' => 20,
            'is_active' => '1',
            'conditions' => [
                'project_nationalities' => ['jordanian'],
                'work_categories' => ['feature_film'],
                'release_methods' => ['cinema'],
                'annex_flags' => ['airport_filming'],
                'governorates' => ['aqaba'],
            ],
        ]);

        $response->assertRedirect(route('admin.approval-routing.index'));

        $this->assertDatabaseHas('approval_routing_rules', [
            'name' => 'Public security to GAM',
            'request_type' => 'application',
            'approval_code' => 'public_security',
            'target_entity_id' => $targetEntity->getKey(),
            'priority' => 20,
            'is_active' => 1,
        ]);
        $this->assertDatabaseHas('approval_routing_rule_audits', [
            'rule_name' => 'Public security to GAM',
            'action' => 'created',
            'changed_by_user_id' => $admin->getKey(),
        ]);
        $this->assertSame([
            'project_nationalities' => ['jordanian'],
            'work_categories' => ['feature_film'],
            'release_methods' => ['cinema'],
            'annex_flags' => ['airport_filming'],
            'governorates' => ['aqaba'],
        ], ApprovalRoutingRule::query()->where('name', 'Public security to GAM')->firstOrFail()->conditions);
    }

    public function test_create_form_groups_annex_triggers_by_form_and_dynamic_options(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();

        $response = $this->actingAs($admin)->get(route('admin.approval-routing.create'));

        $response
            ->assertOk()
            ->assertSee('approval-annex-trigger-list', false)
            ->assertSeeText('Filming locations list')
            ->assertSeeText('Any filled Filming locations list')
            ->assertSeeText('Location type')
            ->assertSeeText('Reserves')
            ->assertSee('value="location_type_reserves"', false)
            ->assertSeeText('Special location requirements')
            ->assertSeeText('Road closures')
            ->assertSee('value="special_requirement_road_closures"', false)
            ->assertSeeText('Equipment categories')
            ->assertSeeText('Camera equipment')
            ->assertSee('value="imported_equipment_category_camera_equipment"', false)
            ->assertSeeText('Shipping methods')
            ->assertSee('value="imported_equipment_shipping_method_shipping"', false)
            ->assertSeeText('Entry points')
            ->assertSee('value="imported_equipment_entry_point_queen_alia_international_airport"', false)
            ->assertSeeText('Support authority')
            ->assertSeeText('Public Security')
            ->assertSee('value="public_security_support"', false)
            ->assertSeeText('Army')
            ->assertSee('value="military_support"', false)
            ->assertSeeText('Airports')
            ->assertSee('value="airport_filming_airport_queen_alia_international_airport"', false);
    }

    public function test_form_lookup_child_options_are_dynamic_in_approval_routing(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();

        FormLookupOption::query()->create([
            'type' => FormLookupOption::TYPE_EQUIPMENT_CATEGORY,
            'code' => 'test_routing_category',
            'name_en' => 'Test routing category',
            'name_ar' => 'تصنيف توجيه اختبار',
            'sort_order' => 999,
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.approval-routing.create'));

        $response
            ->assertOk()
            ->assertSeeText('Test routing category')
            ->assertSee('value="imported_equipment_category_test_routing_category"', false)
            ->assertDontSee('value="military_equipment_category_test_routing_category"', false);
    }

    public function test_specific_annex_child_trigger_removes_broad_form_trigger(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $targetEntity = Entity::query()->where('code', 'public-security-directorate')->firstOrFail();

        $response = $this->actingAs($admin)->post(route('admin.approval-routing.store'), [
            'name' => 'Public security for reserve locations only',
            'request_type' => 'application',
            'approval_code' => 'public_security',
            'target_entity_id' => $targetEntity->getKey(),
            'priority' => 30,
            'is_active' => '1',
            'conditions' => [
                'annex_flags' => ['filming_locations', 'location_type_reserves'],
            ],
        ]);

        $response->assertRedirect(route('admin.approval-routing.index'));

        $conditions = ApprovalRoutingRule::query()
            ->where('name', 'Public security for reserve locations only')
            ->firstOrFail()
            ->conditions;

        $this->assertSame(['location_type_reserves'], data_get($conditions, 'annex_flags'));
        $this->assertNotContains('filming_locations', data_get($conditions, 'annex_flags'));
    }

    public function test_mixed_project_nationalities_match_international_routing_rules(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        [$applicant] = $this->createApplicantContext();
        $targetEntity = Entity::query()->where('code', 'public-security-directorate')->firstOrFail();

        ApprovalRoutingRule::query()
            ->where('request_type', 'application')
            ->update(['is_active' => false]);

        ApprovalRoutingRule::query()->create([
            'name' => 'International projects to PSD',
            'request_type' => 'application',
            'approval_code' => 'public_security',
            'target_entity_id' => $targetEntity->getKey(),
            'conditions' => [
                'project_nationalities' => ['international'],
                'work_categories' => [],
                'release_methods' => [],
                'annex_flags' => [],
                'governorates' => [],
            ],
            'priority' => 10,
            'is_active' => true,
        ]);

        $this->actingAs($applicant)->post(route('applications.store'), $this->applicationPayload([
            'project_nationalities' => ['jordanian', 'egyptian'],
            'director_nationality' => 'egyptian',
            'international_producer_email' => 'international-routing@example.com',
            'international_producer_profile_url' => 'https://example.com/international-routing',
            'international_producer_address' => 'Cairo',
            'international_producer_website' => 'https://international-routing.example.com',
            'international_liaison_name' => 'International Routing Liaison',
            'international_liaison_email' => 'international-routing-liaison@example.com',
            'international_liaison_mobile' => '+962799111111',
            'international_account_exists' => '1',
        ]));

        $application = Application::query()->firstOrFail();
        $routes = app(ApprovalRoutingService::class)->routesForApplication($application);

        $this->assertTrue($routes->contains(fn (array $route): bool => $route['target_entity_id'] === $targetEntity->getKey()));
    }

    public function test_application_submission_uses_dynamic_target_entity_for_authority_approval(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        [$applicant] = $this->createApplicantContext();
        [$targetAuthorityUser, $targetEntity] = $this->createAuthorityContextForEntity('greater-amman-municipality', [
            'email' => 'gam-reviewer@example.com',
            'username' => 'gam-reviewer',
        ]);
        [$defaultAuthorityUser] = $this->createAuthorityContextForEntity('public-security-directorate', [
            'email' => 'psd-reviewer@example.com',
            'username' => 'psd-reviewer',
        ]);

        ApprovalRoutingRule::query()
            ->where('request_type', 'application')
            ->where('approval_code', '!=', 'public_security')
            ->update(['is_active' => false]);

        ApprovalRoutingRule::query()
            ->where('request_type', 'application')
            ->where('approval_code', 'public_security')
            ->update(['is_active' => false]);

        ApprovalRoutingRule::query()->create([
            'name' => 'Route public security to GAM',
            'request_type' => 'application',
            'approval_code' => 'public_security',
            'target_entity_id' => $targetEntity->getKey(),
            'conditions' => [
                'project_nationalities' => ['jordanian'],
                'work_categories' => ['feature_film'],
                'release_methods' => ['cinema'],
            ],
            'priority' => 10,
            'is_active' => true,
        ]);

        $this->actingAs($applicant)->post(route('applications.store'), $this->applicationPayload([
            'required_approvals' => ['public_security'],
        ]));

        $application = Application::query()->firstOrFail();

        $response = $this->actingAs($applicant)->post(route('applications.submit', $application));

        $response->assertRedirect(route('applications.show', $application));
        $this->assertDatabaseMissing('application_authority_approvals', [
            'application_id' => $application->getKey(),
        ]);

        $this->syncAuthorityApprovals($application);

        $this->assertDatabaseHas('application_authority_approvals', [
            'application_id' => $application->getKey(),
            'authority_code' => 'public_security',
            'entity_id' => $targetEntity->getKey(),
            'status' => 'pending',
        ]);

        $this->assertDatabaseMissing('application_authority_approvals', [
            'application_id' => $application->getKey(),
            'authority_code' => 'public_security',
            'entity_id' => Entity::query()->where('code', 'public-security-directorate')->value('id'),
        ]);

        $this->assertTrue($targetAuthorityUser->fresh()->unreadNotifications->contains(
            fn ($notification) => data_get($notification->data, 'type_key') === 'authority_approval_requested'
        ));
        $this->assertFalse($defaultAuthorityUser->fresh()->unreadNotifications->contains(
            fn ($notification) => data_get($notification->data, 'type_key') === 'authority_approval_requested'
        ));
    }

    public function test_application_submission_can_route_authority_approval_from_annex_conditions(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        [$applicant] = $this->createApplicantContext();
        $targetEntity = Entity::query()->where('code', 'ministry-of-interior')->firstOrFail();

        ApprovalRoutingRule::query()
            ->where('request_type', 'application')
            ->update(['is_active' => false]);

        $rule = ApprovalRoutingRule::query()->create([
            'name' => 'Airport annex route',
            'request_type' => 'application',
            'approval_code' => 'airports',
            'target_entity_id' => $targetEntity->getKey(),
            'conditions' => [
                'annex_flags' => ['airport_filming'],
                'governorates' => ['aqaba'],
            ],
            'priority' => 10,
            'is_active' => true,
        ]);

        $filmingStart = now()->addDays(10)->toDateString();
        $filmingEnd = now()->addDays(11)->toDateString();

        $this->actingAs($applicant)->post(route('applications.store'), $this->applicationPayload([
            'project_name' => 'Airport Annex Shoot',
            'filming_locations' => [[
                'governorate' => 'aqaba',
                'location_name' => 'King Hussein International Airport',
                'address' => 'King Hussein International Airport map pin',
                'location_type' => 'public_locations',
                'start_date' => $filmingStart,
                'end_date' => $filmingEnd,
            ]],
            'airport_filming_airport_name' => 'King Hussein International Airport',
            'airport_filming_area' => 'Terminal and apron',
            'airport_filming_date' => $filmingStart,
            'airport_filming_crew_count' => 18,
            'airport_filming_notes' => 'Requires airport coordination.',
            'airport_people' => [[
                'full_name' => 'International Airport Coordinator',
                'nationality' => 'egyptian',
                'mother_name' => 'Mariam',
                'identity_number' => 'P1234567',
                'profession' => 'Coordinator',
                'address_phone' => 'Aqaba +962790000000',
                'entry_reason' => 'Filming coordination',
                'target_area' => 'Terminal and apron',
            ]],
        ]));

        $application = Application::query()->where('project_name', 'Airport Annex Shoot')->firstOrFail();

        $response = $this->actingAs($applicant)->post(route('applications.submit', $application));

        $response->assertRedirect(route('applications.show', $application));
        $this->assertDatabaseMissing('application_authority_approvals', [
            'application_id' => $application->getKey(),
        ]);

        $this->syncAuthorityApprovals($application);

        $this->assertDatabaseHas('application_authority_approvals', [
            'application_id' => $application->getKey(),
            'authority_code' => 'airports',
            'entity_id' => $targetEntity->getKey(),
            'approval_routing_rule_id' => $rule->getKey(),
            'status' => 'pending',
        ]);

        $this->assertSame(['airports'], data_get($application->fresh()->metadata, 'requirements.required_approvals'));

        $this->actingAs($applicant)->post(route('applications.store'), $this->applicationPayload([
            'project_name' => 'Non Airport Annex Shoot',
            'amman_governor' => AmmanGovernor::FORM,
            'filming_locations' => [[
                'governorate' => 'amman',
                ...AmmanGovernor::HOURS,
                'location_name' => 'Downtown Amman',
                'address' => 'Downtown Amman map pin',
                'location_type' => 'public_locations',
                'start_date' => $filmingStart,
                'end_date' => $filmingEnd,
            ]],
        ]));

        $nonMatchingApplication = Application::query()->where('project_name', 'Non Airport Annex Shoot')->firstOrFail();

        $this->actingAs($applicant)->post(route('applications.submit', $nonMatchingApplication));

        $this->assertDatabaseMissing('application_authority_approvals', [
            'application_id' => $nonMatchingApplication->getKey(),
            'authority_code' => 'airports',
            'entity_id' => $targetEntity->getKey(),
        ]);
        $this->assertSame([], data_get($nonMatchingApplication->fresh()->metadata, 'requirements.required_approvals'));
    }

    public function test_application_submission_can_route_from_security_support_annex_forms(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->travelTo(now()->setDate(2026, 4, 1));
        $this->seed(AccessControlSeeder::class);

        [$applicant] = $this->createApplicantContext();
        $publicSecurityEntity = Entity::query()->where('code', 'public-security-directorate')->firstOrFail();
        $militaryEntity = Entity::query()->where('code', 'military-media-directorate')->firstOrFail();

        ApprovalRoutingRule::query()
            ->where('request_type', 'application')
            ->update(['is_active' => false]);

        $publicSecurityRule = ApprovalRoutingRule::query()->create([
            'name' => 'Public security support schedule route',
            'request_type' => 'application',
            'approval_code' => 'public_security',
            'target_entity_id' => $publicSecurityEntity->getKey(),
            'conditions' => ['annex_flags' => ['public_security_support']],
            'priority' => 10,
            'is_active' => true,
        ]);

        $militaryRule = ApprovalRoutingRule::query()->create([
            'name' => 'Military support schedule route',
            'request_type' => 'application',
            'approval_code' => 'military_border',
            'target_entity_id' => $militaryEntity->getKey(),
            'conditions' => ['annex_flags' => ['military_support']],
            'priority' => 20,
            'is_active' => true,
        ]);

        $this->actingAs($applicant)->post(route('applications.store'), $this->applicationPayload([
            'project_name' => 'Security Schedule Shoot',
            'amman_governor' => AmmanGovernor::FORM,
            'filming_locations' => [
                [
                    'governorate' => 'amman',
                    ...AmmanGovernor::HOURS,
                    'start_date' => '2026-05-04',
                    'end_date' => '2026-05-05',
                    'location_name' => 'Downtown Amman',
                    'address' => 'Downtown Amman map pin',
                    'location_type' => 'public_locations',
                    'support_requirements' => [
                        ['authority' => 'public_security', 'date' => '2026-05-04', 'time_from' => '08:00', 'time_to' => '12:00', 'requirement' => 'Traffic escort', 'notes' => 'Lockup support'],
                        ['authority' => 'military', 'date' => '2026-05-05', 'time_from' => '09:00', 'time_to' => '11:00', 'requirement' => 'Military escort', 'notes' => 'Controlled access'],
                    ],
                ],
            ],
        ]));

        $application = Application::query()->where('project_name', 'Security Schedule Shoot')->firstOrFail();

        $this->actingAs($applicant)
            ->post(route('applications.submit', $application))
            ->assertRedirect(route('applications.show', $application));

        $this->syncAuthorityApprovals($application);

        $this->assertDatabaseHas('application_authority_approvals', [
            'application_id' => $application->getKey(),
            'authority_code' => 'public_security',
            'entity_id' => $publicSecurityEntity->getKey(),
            'approval_routing_rule_id' => $publicSecurityRule->getKey(),
            'status' => 'pending',
        ]);
        $this->assertDatabaseHas('application_authority_approvals', [
            'application_id' => $application->getKey(),
            'authority_code' => 'military_border',
            'entity_id' => $militaryEntity->getKey(),
            'approval_routing_rule_id' => $militaryRule->getKey(),
            'status' => 'pending',
        ]);
        $this->assertSame(
            ['public_security', 'military_border'],
            data_get($application->fresh()->metadata, 'requirements.required_approvals')
        );
    }

    public function test_access_control_seed_creates_default_annex_conditional_routing_rules(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $customsEntity = Entity::query()->where('code', 'jordan-customs')->firstOrFail();
        $militaryEntity = Entity::query()->where('code', 'military-media-directorate')->firstOrFail();

        $customsRule = ApprovalRoutingRule::query()
            ->where('approval_code', 'customs')
            ->where('target_entity_id', $customsEntity->getKey())
            ->firstOrFail();
        $militaryRule = ApprovalRoutingRule::query()
            ->where('approval_code', 'military_border')
            ->where('target_entity_id', $militaryEntity->getKey())
            ->firstOrFail();

        $this->assertTrue($customsRule->is_active);
        $this->assertSame(80, (int) $customsRule->priority);
        $this->assertSame(['annex_flags' => ['imported_equipment']], $customsRule->conditions);
        $this->assertSame([
            'annex_flags' => [
                'military_support',
                'location_type_border_areas',
                'special_requirement_armed_forces',
            ],
        ], $militaryRule->conditions);
        $this->assertSame(['jordan-customs'], ApplicationWorkflowRegistry::entityCodesForApproval('customs'));
        $this->assertContains('military_border', ApplicationWorkflowRegistry::approvalCodesForEntity($militaryEntity));
    }

    public function test_empty_routing_conditions_do_not_route_without_a_form_signal(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        [$applicant, $entity] = $this->createApplicantContext();
        $targetEntity = Entity::query()->where('code', 'public-security-directorate')->firstOrFail();

        ApprovalRoutingRule::query()
            ->where('request_type', 'application')
            ->update(['is_active' => false]);

        ApprovalRoutingRule::query()->create([
            'name' => 'Legacy broad public security rule',
            'request_type' => 'application',
            'approval_code' => 'public_security',
            'target_entity_id' => $targetEntity->getKey(),
            'conditions' => [],
            'priority' => 10,
            'is_active' => true,
        ]);

        $application = Application::query()->create([
            'code' => 'REQ-EMPTY-RULE',
            'entity_id' => $entity->getKey(),
            'submitted_by_user_id' => $applicant->getKey(),
            'project_name' => 'No Form Signal',
            'project_nationality' => 'jordanian',
            'work_category' => 'feature_film',
            'release_method' => 'cinema',
            'planned_start_date' => '2026-05-01',
            'planned_end_date' => '2026-05-10',
            'project_summary' => 'This request has no filled annex routing signal.',
            'status' => 'submitted',
            'current_stage' => 'intake',
            'metadata' => [
                'requirements' => [
                    'required_approvals' => ['public_security'],
                ],
                'annex' => [],
            ],
        ]);

        $this->assertTrue(app(ApprovalRoutingService::class)->routesForApplication($application)->isEmpty());

        $this->syncAuthorityApprovals($application);

        $this->assertDatabaseMissing('application_authority_approvals', [
            'application_id' => $application->getKey(),
        ]);
        $this->assertSame([], data_get($application->fresh()->metadata, 'requirements.required_approvals'));
    }

    public function test_location_support_requirement_routes_directly_to_its_selected_authority(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        [$applicant, $entity] = $this->createApplicantContext();
        $authority = Entity::query()->where('code', 'royal-society-for-the-conservation-of-nature')->firstOrFail();
        $requirement = FormLookupOption::query()
            ->ofType(FormLookupOption::TYPE_SPECIAL_LOCATION_REQUIREMENT)
            ->where('code', 'road_closures')
            ->firstOrFail();
        $requirement->entities()->syncWithoutDetaching([$authority->getKey()]);
        ApprovalRoutingRule::query()->where('request_type', 'application')->update(['is_active' => false]);

        $application = Application::query()->create([
            'code' => 'REQ-LOCATION-SUPPORT-DIRECT',
            'entity_id' => $entity->getKey(),
            'submitted_by_user_id' => $applicant->getKey(),
            'project_name' => 'Direct Location Support',
            'project_nationality' => 'jordanian',
            'work_category' => 'feature_film',
            'release_method' => 'cinema',
            'planned_start_date' => '2026-08-01',
            'planned_end_date' => '2026-08-10',
            'project_summary' => 'Direct authority routing test.',
            'status' => 'submitted',
            'current_stage' => 'intake',
            'metadata' => [
                'annex' => [
                    'location_support_requirements' => [[
                        'authority' => $authority->code,
                        'requirement' => $requirement->code,
                    ]],
                ],
            ],
        ]);

        $routes = app(ApprovalRoutingService::class)->routesForApplication($application);

        $this->assertCount(1, $routes);
        $this->assertSame('location_support__'.$authority->code, $routes->first()['approval_code']);
        $this->assertSame($authority->getKey(), $routes->first()['target_entity_id']);

        $approvals = app(ApplicationAuthorityApprovalSyncService::class)->sync($application);

        $this->assertCount(1, $approvals);
        $this->assertDatabaseHas('application_authority_approvals', [
            'application_id' => $application->getKey(),
            'authority_code' => 'location_support__'.$authority->code,
            'entity_id' => $authority->getKey(),
        ]);
    }

    public function test_location_support_route_does_not_duplicate_an_existing_rule_target(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        [$applicant, $entity] = $this->createApplicantContext();
        $authority = Entity::query()->where('code', 'royal-society-for-the-conservation-of-nature')->firstOrFail();
        $requirement = FormLookupOption::query()
            ->ofType(FormLookupOption::TYPE_SPECIAL_LOCATION_REQUIREMENT)
            ->where('code', 'road_closures')
            ->firstOrFail();
        $requirement->entities()->syncWithoutDetaching([$authority->getKey()]);
        ApprovalRoutingRule::query()->where('request_type', 'application')->update(['is_active' => false]);
        ApprovalRoutingRule::query()->create([
            'name' => 'Environment location support route',
            'request_type' => 'application',
            'approval_code' => 'environment',
            'target_entity_id' => $authority->getKey(),
            'conditions' => ['annex_flags' => ['filming_locations']],
            'priority' => 10,
            'is_active' => true,
        ]);

        $application = Application::query()->create([
            'code' => 'REQ-LOCATION-SUPPORT-UNIQUE',
            'entity_id' => $entity->getKey(),
            'submitted_by_user_id' => $applicant->getKey(),
            'project_name' => 'Unique Location Support',
            'project_nationality' => 'jordanian',
            'work_category' => 'feature_film',
            'release_method' => 'cinema',
            'planned_start_date' => '2026-08-01',
            'planned_end_date' => '2026-08-10',
            'project_summary' => 'Deduplicated authority routing test.',
            'status' => 'submitted',
            'current_stage' => 'intake',
            'metadata' => [
                'annex' => [
                    'filming_locations' => [['location_name' => 'Protected Area']],
                    'location_support_requirements' => [[
                        'authority' => $authority->code,
                        'requirement' => $requirement->code,
                    ]],
                ],
            ],
        ]);

        $routes = app(ApprovalRoutingService::class)->routesForApplication($application);

        $this->assertCount(1, $routes->where('target_entity_id', $authority->getKey()));
        $this->assertSame('environment', $routes->first()['approval_code']);
    }

    public function test_application_workflow_approval_map_uses_one_structured_shape(): void
    {
        $this->refreshApplicationWithLocale('en');

        $this->seed(AccessControlSeeder::class);
        $this->assertNotEmpty(ApplicationWorkflowRegistry::approvalAuthorityMap());

        foreach (ApplicationWorkflowRegistry::approvalAuthorityMap() as $approvalCode => $entries) {
            $this->assertIsArray($entries, "Approval {$approvalCode} must be a list of structured entries.");

            foreach ($entries as $entry) {
                $this->assertIsArray($entry, "Approval {$approvalCode} contains a non-structured mapping entry.");
                $this->assertArrayHasKey('entity_code', $entry);
                $this->assertArrayHasKey('name', $entry);
                $this->assertArrayHasKey('conditions', $entry);
                $this->assertArrayHasKey('priority', $entry);
                $this->assertIsString($entry['entity_code']);
                $this->assertNotSame('', trim($entry['entity_code']));
                $this->assertIsString($entry['name']);
                $this->assertNotSame('', trim($entry['name']));
                $this->assertIsArray($entry['conditions']);
                $this->assertIsInt($entry['priority']);
            }
        }
    }

    public function test_seeded_customs_rule_routes_imported_equipment_annex(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        [$applicant] = $this->createApplicantContext();
        $customsEntity = Entity::query()->where('code', 'jordan-customs')->firstOrFail();
        $customsRule = ApprovalRoutingRule::query()
            ->where('approval_code', 'customs')
            ->where('target_entity_id', $customsEntity->getKey())
            ->firstOrFail();

        ApprovalRoutingRule::query()
            ->where('request_type', 'application')
            ->where('approval_code', '!=', 'customs')
            ->update(['is_active' => false]);

        $this->actingAs($applicant)->post(route('applications.store'), $this->applicationPayload([
            'project_name' => 'Customs Equipment Shoot',
            'imported_equipment' => [[
                'transport_group' => 'shipping',
                'shipping_company_name' => 'Jordan Freight',
                'invoice_number' => 'INV-1001',
                'arrival_date' => '2026-05-01',
                'customs_center' => 'queen_alia_international_airport',
                'attachment' => $this->fakePdf('equipment-invoice.pdf'),
            ]],
            'shipping_equipment_acknowledged' => '1',
        ]));

        $application = Application::query()->where('project_name', 'Customs Equipment Shoot')->firstOrFail();

        $this->actingAs($applicant)->post(route('applications.submit', $application));
        $this->assertDatabaseMissing('application_authority_approvals', [
            'application_id' => $application->getKey(),
        ]);

        $this->syncAuthorityApprovals($application);

        $this->assertDatabaseHas('application_authority_approvals', [
            'application_id' => $application->getKey(),
            'authority_code' => 'customs',
            'entity_id' => $customsEntity->getKey(),
            'approval_routing_rule_id' => $customsRule->getKey(),
            'status' => 'pending',
        ]);
        $this->assertSame(['customs'], data_get($application->fresh()->metadata, 'requirements.required_approvals'));
    }

    public function test_application_routes_from_lookup_backed_annex_child_conditions(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        [$applicant] = $this->createApplicantContext();
        $customsEntity = Entity::query()->where('code', 'jordan-customs')->firstOrFail();

        ApprovalRoutingRule::query()
            ->where('request_type', 'application')
            ->update(['is_active' => false]);

        $rule = ApprovalRoutingRule::query()->create([
            'name' => 'Customs for camera equipment only',
            'request_type' => 'application',
            'approval_code' => 'customs',
            'target_entity_id' => $customsEntity->getKey(),
            'conditions' => [
                'annex_flags' => ['imported_equipment_category_camera_equipment'],
            ],
            'priority' => 10,
            'is_active' => true,
        ]);

        $this->actingAs($applicant)->post(route('applications.store'), $this->applicationPayload([
            'project_name' => 'Camera Category Routing',
            'imported_equipment' => [[
                'transport_group' => 'traveler',
                'item' => 'Cinema camera',
                'serial_number' => 'CAM-1',
                'traveler_name' => 'Camera Operator',
                'quantity' => 1,
                'unit_value' => 25000,
                'classification' => 'camera_equipment',
                'entry_point' => 'queen_alia_international_airport',
            ]],
            'equipment_travelers' => [[
                'traveler_name' => 'Camera Operator',
                'arrival_date' => '2026-05-01',
                'arrival_flight_number' => 'RJ101',
                'departure_date' => '2026-05-15',
                'departure_flight_number' => 'RJ102',
                'passport_image' => UploadedFile::fake()->image('camera-operator-passport.jpg'),
            ]],
            'traveler_equipment_acknowledged' => '1',
        ]));

        $application = Application::query()->where('project_name', 'Camera Category Routing')->firstOrFail();

        $this->actingAs($applicant)->post(route('applications.submit', $application));
        $this->syncAuthorityApprovals($application);

        $this->assertDatabaseHas('application_authority_approvals', [
            'application_id' => $application->getKey(),
            'authority_code' => 'customs',
            'entity_id' => $customsEntity->getKey(),
            'approval_routing_rule_id' => $rule->getKey(),
            'status' => 'pending',
        ]);
        $this->assertSame(['customs'], data_get($application->fresh()->metadata, 'requirements.required_approvals'));
    }

    public function test_targeted_authority_can_open_inbox_for_non_default_routing_entity(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        [$applicant] = $this->createApplicantContext();
        [$targetAuthorityUser, $targetEntity] = $this->createAuthorityContextForEntity('greater-amman-municipality', [
            'email' => 'gam2-reviewer@example.com',
            'username' => 'gam2-reviewer',
        ]);

        ApprovalRoutingRule::query()
            ->where('request_type', 'application')
            ->where('approval_code', 'public_security')
            ->update(['is_active' => false]);

        ApprovalRoutingRule::query()->create([
            'name' => 'Public security to municipality for cinema work',
            'request_type' => 'application',
            'approval_code' => 'public_security',
            'target_entity_id' => $targetEntity->getKey(),
            'conditions' => [
                'release_methods' => ['cinema'],
            ],
            'priority' => 10,
            'is_active' => true,
        ]);

        $this->actingAs($applicant)->post(route('applications.store'), $this->applicationPayload([
            'project_name' => 'Dynamic City Shoot',
            'required_approvals' => ['public_security'],
        ]));

        $application = Application::query()->firstOrFail();

        $this->actingAs($applicant)->post(route('applications.submit', $application));
        $this->syncAuthorityApprovals($application);

        $indexResponse = $this->actingAs($targetAuthorityUser)->get(route('authority.applications.index'));

        $indexResponse
            ->assertOk()
            ->assertSeeText('Dynamic City Shoot');

        $showResponse = $this->actingAs($targetAuthorityUser)->get(route('authority.applications.show', $application));

        $showResponse
            ->assertOk()
            ->assertSeeText('Dynamic City Shoot')
            ->assertSeeText($targetEntity->displayName());
    }

    public function test_approval_routing_show_page_displays_audit_history_for_rule_changes(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $firstTarget = Entity::query()->where('code', 'greater-amman-municipality')->firstOrFail();
        $secondTarget = Entity::query()->where('code', 'ministry-of-interior')->firstOrFail();

        $this->actingAs($admin)->post(route('admin.approval-routing.store'), [
            'name' => 'Drones to municipality',
            'request_type' => 'application',
            'approval_code' => 'drones',
            'target_entity_id' => $firstTarget->getKey(),
            'priority' => 40,
            'is_active' => '1',
            'conditions' => [
                'project_nationalities' => ['international'],
                'work_categories' => ['documentary'],
                'release_methods' => ['festival'],
            ],
        ]);

        $rule = ApprovalRoutingRule::query()->where('name', 'Drones to municipality')->firstOrFail();

        $this->actingAs($admin)->post(route('admin.approval-routing.update', $rule), [
            'name' => 'Drones to interior',
            'request_type' => 'application',
            'approval_code' => 'drones',
            'target_entity_id' => $secondTarget->getKey(),
            'priority' => 15,
            'is_active' => '1',
            'conditions' => [
                'project_nationalities' => ['international'],
                'work_categories' => ['feature_film'],
                'release_methods' => ['cinema'],
            ],
        ]);

        $rule->refresh();

        $response = $this->actingAs($admin)->get(route('admin.approval-routing.show', $rule));

        $response
            ->assertOk()
            ->assertSee('approval-routing-show-layout', false)
            ->assertSee('approval-routing-show-audit-table', false)
            ->assertSeeText('Drones to interior')
            ->assertSeeText(__('app.admin.approval_routing.audit_actions.created'))
            ->assertSeeText(__('app.admin.approval_routing.audit_actions.updated'))
            ->assertSeeText($admin->displayName())
            ->assertSeeText('Last changed by')
            ->assertSeeText('Last changed at')
            ->assertSeeText('Last change');

        $this->assertSame(2, ApprovalRoutingRuleAudit::query()->where('approval_routing_rule_id', $rule->getKey())->count());
    }

    public function test_super_admin_can_toggle_approval_routing_rule_status_and_audit_it(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $targetEntity = Entity::query()->where('code', 'greater-amman-municipality')->firstOrFail();

        $rule = ApprovalRoutingRule::query()->create([
            'name' => 'Toggle municipalities route',
            'request_type' => 'application',
            'approval_code' => 'municipalities',
            'target_entity_id' => $targetEntity->getKey(),
            'conditions' => [],
            'priority' => 90,
            'is_active' => true,
        ]);

        $deactivateResponse = $this->actingAs($admin)->post(route('admin.approval-routing.status', $rule), [
            'is_active' => 0,
        ]);

        $deactivateResponse->assertRedirect();
        $this->assertDatabaseHas('approval_routing_rules', [
            'id' => $rule->getKey(),
            'is_active' => 0,
        ]);

        $activateResponse = $this->actingAs($admin)->post(route('admin.approval-routing.status', $rule), [
            'is_active' => 1,
        ]);

        $activateResponse->assertRedirect();
        $this->assertDatabaseHas('approval_routing_rules', [
            'id' => $rule->getKey(),
            'is_active' => 1,
        ]);

        $this->assertDatabaseHas('approval_routing_rule_audits', [
            'approval_routing_rule_id' => $rule->getKey(),
            'action' => 'deactivated',
            'changed_by_user_id' => $admin->getKey(),
        ]);
        $this->assertDatabaseHas('approval_routing_rule_audits', [
            'approval_routing_rule_id' => $rule->getKey(),
            'action' => 'activated',
            'changed_by_user_id' => $admin->getKey(),
        ]);
    }

    public function test_super_admin_cannot_create_duplicate_active_rule_with_same_signature(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $targetEntity = Entity::query()->where('code', 'greater-amman-municipality')->firstOrFail();

        ApprovalRoutingRule::query()->create([
            'name' => 'Existing municipalities rule',
            'request_type' => 'application',
            'approval_code' => 'municipalities',
            'target_entity_id' => $targetEntity->getKey(),
            'conditions' => [
                'project_nationalities' => ['jordanian'],
                'work_categories' => ['feature_film'],
                'release_methods' => ['cinema'],
            ],
            'priority' => 25,
            'is_active' => true,
        ]);
        $countBefore = ApprovalRoutingRule::query()->where('approval_code', 'municipalities')->count();

        $response = $this->from(route('admin.approval-routing.create'))
            ->actingAs($admin)
            ->post(route('admin.approval-routing.store'), [
                'name' => 'Duplicate municipalities rule',
                'request_type' => 'application',
                'approval_code' => 'municipalities',
                'target_entity_id' => $targetEntity->getKey(),
                'priority' => 30,
                'is_active' => '1',
                'conditions' => [
                    'project_nationalities' => ['jordanian'],
                    'work_categories' => ['feature_film'],
                    'release_methods' => ['cinema'],
                ],
            ]);

        $response
            ->assertRedirect(route('admin.approval-routing.create'))
            ->assertSessionHasErrors('approval_code');

        $this->assertSame($countBefore, ApprovalRoutingRule::query()->where('approval_code', 'municipalities')->count());
        $this->assertDatabaseMissing('approval_routing_rules', [
            'name' => 'Duplicate municipalities rule',
        ]);
    }

    public function test_index_conflict_report_flags_shadowed_narrow_rule(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $targetEntity = Entity::query()->where('code', 'greater-amman-municipality')->firstOrFail();

        ApprovalRoutingRule::query()->create([
            'name' => 'Broad municipalities route',
            'request_type' => 'application',
            'approval_code' => 'municipalities',
            'target_entity_id' => $targetEntity->getKey(),
            'conditions' => [
                'project_nationalities' => [],
                'work_categories' => ['feature_film', 'documentary'],
                'release_methods' => [],
            ],
            'priority' => 10,
            'is_active' => true,
        ]);

        ApprovalRoutingRule::query()->create([
            'name' => 'Feature film municipalities route',
            'request_type' => 'application',
            'approval_code' => 'municipalities',
            'target_entity_id' => $targetEntity->getKey(),
            'conditions' => [
                'project_nationalities' => [],
                'work_categories' => ['feature_film'],
                'release_methods' => [],
            ],
            'priority' => 50,
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.approval-routing.index'));

        $response
            ->assertOk()
            ->assertSee('approval-routing-index-layout', false)
            ->assertSee('approval-routing-conflict-table', false)
            ->assertSee('approval-routing-rules-table', false)
            ->assertSeeText('Priority Conflict Report')
            ->assertSeeText('Shadowed rule')
            ->assertSeeText('Broad municipalities route')
            ->assertSeeText('Feature film municipalities route')
            ->assertSeeText('Tighten the broader rule or raise the narrower rule priority if it is meant to change the routing outcome.');
    }

    public function test_index_conflict_report_flags_same_priority_overlap(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $targetEntity = Entity::query()->where('code', 'greater-amman-municipality')->firstOrFail();

        ApprovalRoutingRule::query()->create([
            'name' => 'Cinema municipalities route',
            'request_type' => 'application',
            'approval_code' => 'municipalities',
            'target_entity_id' => $targetEntity->getKey(),
            'conditions' => [
                'project_nationalities' => ['jordanian'],
                'work_categories' => ['feature_film', 'documentary'],
                'release_methods' => ['cinema'],
            ],
            'priority' => 30,
            'is_active' => true,
        ]);

        ApprovalRoutingRule::query()->create([
            'name' => 'Documentary cinema municipalities route',
            'request_type' => 'application',
            'approval_code' => 'municipalities',
            'target_entity_id' => $targetEntity->getKey(),
            'conditions' => [
                'project_nationalities' => ['jordanian'],
                'work_categories' => ['documentary'],
                'release_methods' => ['cinema', 'festival'],
            ],
            'priority' => 30,
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.approval-routing.index'));

        $response
            ->assertOk()
            ->assertSeeText('Priority Conflict Report')
            ->assertSeeText('Same-priority overlap')
            ->assertSeeText('Cinema municipalities route')
            ->assertSeeText('Documentary cinema municipalities route')
            ->assertSeeText('Give one rule a clearer priority or separate their conditions so the same application never depends on tie ordering.');
    }

    public function test_index_can_filter_rule_directory_to_only_shadowed_risky_rules(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $targetEntity = Entity::query()->where('code', 'greater-amman-municipality')->firstOrFail();

        ApprovalRoutingRule::query()->create([
            'name' => 'Broad heritage route',
            'request_type' => 'application',
            'approval_code' => 'heritage',
            'target_entity_id' => $targetEntity->getKey(),
            'conditions' => [
                'project_nationalities' => [],
                'work_categories' => ['feature_film', 'documentary'],
                'release_methods' => [],
            ],
            'priority' => 10,
            'is_active' => true,
        ]);

        ApprovalRoutingRule::query()->create([
            'name' => 'Feature heritage route',
            'request_type' => 'application',
            'approval_code' => 'heritage',
            'target_entity_id' => $targetEntity->getKey(),
            'conditions' => [
                'project_nationalities' => [],
                'work_categories' => ['feature_film'],
                'release_methods' => [],
            ],
            'priority' => 40,
            'is_active' => true,
        ]);

        ApprovalRoutingRule::query()->create([
            'name' => 'Safe environment route',
            'request_type' => 'application',
            'approval_code' => 'environment',
            'target_entity_id' => $targetEntity->getKey(),
            'conditions' => [
                'project_nationalities' => ['international'],
                'work_categories' => ['series'],
                'release_methods' => ['streaming'],
            ],
            'priority' => 70,
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.approval-routing.index', [
            'risk' => 'shadowed_rule',
        ]));

        $response
            ->assertOk()
            ->assertSeeText('Shadowed rule')
            ->assertSeeText('Broad heritage route')
            ->assertSeeText('Feature heritage route');
    }

    public function test_super_admin_can_bulk_deactivate_risky_rules_from_conflict_report(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $targetEntity = Entity::query()->where('code', 'greater-amman-municipality')->firstOrFail();

        $broadRule = ApprovalRoutingRule::query()->create([
            'name' => 'Broad municipalities bulk route',
            'request_type' => 'application',
            'approval_code' => 'municipalities',
            'target_entity_id' => $targetEntity->getKey(),
            'conditions' => [
                'project_nationalities' => [],
                'work_categories' => ['feature_film', 'documentary'],
                'release_methods' => [],
            ],
            'priority' => 10,
            'is_active' => true,
        ]);

        $narrowRule = ApprovalRoutingRule::query()->create([
            'name' => 'Narrow municipalities bulk route',
            'request_type' => 'application',
            'approval_code' => 'municipalities',
            'target_entity_id' => $targetEntity->getKey(),
            'conditions' => [
                'project_nationalities' => [],
                'work_categories' => ['feature_film'],
                'release_methods' => [],
            ],
            'priority' => 30,
            'is_active' => true,
        ]);

        $safeRule = ApprovalRoutingRule::query()->create([
            'name' => 'Safe heritage route',
            'request_type' => 'application',
            'approval_code' => 'heritage',
            'target_entity_id' => $targetEntity->getKey(),
            'conditions' => [
                'project_nationalities' => ['international'],
                'work_categories' => ['series'],
                'release_methods' => ['streaming'],
            ],
            'priority' => 70,
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->post(route('admin.approval-routing.bulk-status'), [
            'rule_ids' => [$broadRule->getKey(), $narrowRule->getKey()],
            'is_active' => 0,
            'redirect_risk' => 'shadowed_rule',
        ]);

        $response->assertRedirect(route('admin.approval-routing.index', [
            'risk' => 'shadowed_rule',
        ]));

        $this->assertDatabaseHas('approval_routing_rules', [
            'id' => $broadRule->getKey(),
            'is_active' => 0,
        ]);
        $this->assertDatabaseHas('approval_routing_rules', [
            'id' => $narrowRule->getKey(),
            'is_active' => 0,
        ]);
        $this->assertDatabaseHas('approval_routing_rules', [
            'id' => $safeRule->getKey(),
            'is_active' => 1,
        ]);

        $this->assertDatabaseHas('approval_routing_rule_audits', [
            'approval_routing_rule_id' => $broadRule->getKey(),
            'action' => 'deactivated',
            'changed_by_user_id' => $admin->getKey(),
        ]);
        $this->assertDatabaseHas('approval_routing_rule_audits', [
            'approval_routing_rule_id' => $narrowRule->getKey(),
            'action' => 'deactivated',
            'changed_by_user_id' => $admin->getKey(),
        ]);
    }

    public function test_create_page_can_start_from_duplicated_rule_as_inactive_draft(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $targetEntity = Entity::query()->where('code', 'greater-amman-municipality')->firstOrFail();

        $rule = ApprovalRoutingRule::query()->create([
            'name' => 'Original municipalities route',
            'request_type' => 'application',
            'approval_code' => 'municipalities',
            'target_entity_id' => $targetEntity->getKey(),
            'conditions' => [
                'project_nationalities' => ['jordanian'],
                'work_categories' => ['feature_film'],
                'release_methods' => ['cinema'],
            ],
            'priority' => 20,
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.approval-routing.create', [
            'duplicate_rule_id' => $rule->getKey(),
        ]));

        $response
            ->assertOk()
            ->assertSeeText('You are starting from a copy of Original municipalities route.')
            ->assertSee('value="Original municipalities route Draft"', false)
            ->assertSee('value="20"', false)
            ->assertDontSee('name="is_active" type="checkbox" class="form-check-input" value="1" checked', false);
    }

    public function test_edit_page_explains_rule_terminology_and_shows_related_risk_details(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $targetEntity = Entity::query()->where('code', 'greater-amman-municipality')->firstOrFail();

        ApprovalRoutingRule::query()->create([
            'name' => 'Broad heritage edit route',
            'request_type' => 'application',
            'approval_code' => 'heritage',
            'target_entity_id' => $targetEntity->getKey(),
            'conditions' => [
                'project_nationalities' => [],
                'work_categories' => ['feature_film', 'documentary'],
                'release_methods' => [],
            ],
            'priority' => 10,
            'is_active' => true,
        ]);

        $rule = ApprovalRoutingRule::query()->create([
            'name' => 'Narrow heritage edit route',
            'request_type' => 'application',
            'approval_code' => 'heritage',
            'target_entity_id' => $targetEntity->getKey(),
            'conditions' => [
                'project_nationalities' => [],
                'work_categories' => ['feature_film'],
                'release_methods' => [],
            ],
            'priority' => 40,
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.approval-routing.edit', $rule));

        $response
            ->assertOk()
            ->assertSeeText('How Routing Rules Work')
            ->assertSeeText('Why we call it a rule')
            ->assertSeeText('Why This Rule Is Risky')
            ->assertSeeText('Shadowed rule')
            ->assertSeeText('Broad heritage edit route')
            ->assertSeeText('This rule is the one being affected.');
    }

    public function test_index_and_show_pages_display_rule_usage_analytics(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        [$applicant, $entity] = $this->createApplicantContext();
        $targetEntity = Entity::query()->where('code', 'greater-amman-municipality')->firstOrFail();

        $usedRule = ApprovalRoutingRule::query()->create([
            'name' => 'Used municipalities analytics route',
            'request_type' => 'application',
            'approval_code' => 'municipalities',
            'target_entity_id' => $targetEntity->getKey(),
            'conditions' => [],
            'priority' => 10,
            'is_active' => true,
        ]);

        $unusedRule = ApprovalRoutingRule::query()->create([
            'name' => 'Unused municipalities analytics route',
            'request_type' => 'application',
            'approval_code' => 'municipalities',
            'target_entity_id' => $targetEntity->getKey(),
            'conditions' => [
                'work_categories' => ['documentary'],
            ],
            'priority' => 20,
            'is_active' => true,
        ]);

        $application = Application::query()->create([
            'code' => 'REQ-AN-1001',
            'entity_id' => $entity->getKey(),
            'submitted_by_user_id' => $applicant->getKey(),
            'project_name' => 'Analytics Match',
            'project_nationality' => 'jordanian',
            'work_category' => 'feature_film',
            'release_method' => 'cinema',
            'planned_start_date' => '2026-07-01',
            'planned_end_date' => '2026-07-10',
            'project_summary' => 'For rule analytics.',
            'status' => 'submitted',
            'current_stage' => 'authority_review',
            'metadata' => [
                'requirements' => [
                    'required_approvals' => ['municipalities'],
                ],
            ],
        ]);

        $secondApplication = Application::query()->create([
            'code' => 'REQ-AN-1002',
            'entity_id' => $entity->getKey(),
            'submitted_by_user_id' => $applicant->getKey(),
            'project_name' => 'Analytics Match Two',
            'project_nationality' => 'jordanian',
            'work_category' => 'feature_film',
            'release_method' => 'cinema',
            'planned_start_date' => '2026-07-11',
            'planned_end_date' => '2026-07-20',
            'project_summary' => 'For rule analytics two.',
            'status' => 'submitted',
            'current_stage' => 'authority_review',
            'metadata' => [
                'requirements' => [
                    'required_approvals' => ['municipalities'],
                ],
            ],
        ]);

        ApplicationAuthorityApproval::query()->create([
            'application_id' => $application->getKey(),
            'authority_code' => 'municipalities',
            'entity_id' => $targetEntity->getKey(),
            'approval_routing_rule_id' => $usedRule->getKey(),
            'status' => 'approved',
        ]);

        ApplicationAuthorityApproval::query()->create([
            'application_id' => $secondApplication->getKey(),
            'authority_code' => 'municipalities',
            'entity_id' => $targetEntity->getKey(),
            'approval_routing_rule_id' => $usedRule->getKey(),
            'status' => 'pending',
        ]);

        $indexResponse = $this->actingAs($admin)->get(route('admin.approval-routing.index'));

        $indexResponse
            ->assertOk()
            ->assertSee('approval-routing-usage-table', false)
            ->assertSee('approval-routing-rules-table', false)
            ->assertSeeText('Routing Usage Snapshot')
            ->assertSeeText('Used municipalities analytics route')
            ->assertSeeText('2')
            ->assertSeeText('1');

        $showResponse = $this->actingAs($admin)->get(route('admin.approval-routing.show', $usedRule));

        $showResponse
            ->assertOk()
            ->assertSeeText('Usage count')
            ->assertSeeText('Usage by status')
            ->assertSeeText('Pending: 1')
            ->assertSeeText('Approved: 1');

        $unusedShowResponse = $this->actingAs($admin)->get(route('admin.approval-routing.show', $unusedRule));

        $unusedShowResponse
            ->assertOk()
            ->assertSeeText('Usage count')
            ->assertSeeText('0');
    }

    public function test_index_displays_cleanup_review_for_active_rule_maintenance(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        [$applicant, $entity] = $this->createApplicantContext();
        $targetEntity = Entity::query()->where('code', 'greater-amman-municipality')->firstOrFail();

        $unusedRule = ApprovalRoutingRule::query()->create([
            'name' => 'Cleanup unused rule',
            'request_type' => 'application',
            'approval_code' => 'municipalities',
            'target_entity_id' => $targetEntity->getKey(),
            'conditions' => [],
            'priority' => 10,
            'is_active' => true,
        ]);

        $staleRuleId = DB::table('approval_routing_rules')->insertGetId([
            'name' => 'Cleanup stale rule',
            'request_type' => 'application',
            'approval_code' => 'heritage',
            'target_entity_id' => $targetEntity->getKey(),
            'conditions' => json_encode([]),
            'priority' => 20,
            'is_active' => true,
            'created_at' => now()->subDays(120),
            'updated_at' => now()->subDays(120),
        ]);
        $staleRule = ApprovalRoutingRule::query()->findOrFail($staleRuleId);

        $recentRule = ApprovalRoutingRule::query()->create([
            'name' => 'Cleanup recent rule',
            'request_type' => 'application',
            'approval_code' => 'environment',
            'target_entity_id' => $targetEntity->getKey(),
            'conditions' => [],
            'priority' => 30,
            'is_active' => true,
        ]);

        $applicationOne = Application::query()->create([
            'code' => 'REQ-CL-1001',
            'entity_id' => $entity->getKey(),
            'submitted_by_user_id' => $applicant->getKey(),
            'project_name' => 'Cleanup One',
            'project_nationality' => 'jordanian',
            'work_category' => 'feature_film',
            'release_method' => 'cinema',
            'planned_start_date' => '2026-08-01',
            'planned_end_date' => '2026-08-10',
            'project_summary' => 'Cleanup analytics one.',
            'status' => 'submitted',
            'current_stage' => 'authority_review',
            'metadata' => [
                'requirements' => [
                    'required_approvals' => ['heritage'],
                ],
            ],
        ]);

        $applicationTwo = Application::query()->create([
            'code' => 'REQ-CL-1002',
            'entity_id' => $entity->getKey(),
            'submitted_by_user_id' => $applicant->getKey(),
            'project_name' => 'Cleanup Two',
            'project_nationality' => 'jordanian',
            'work_category' => 'feature_film',
            'release_method' => 'cinema',
            'planned_start_date' => '2026-08-11',
            'planned_end_date' => '2026-08-20',
            'project_summary' => 'Cleanup analytics two.',
            'status' => 'submitted',
            'current_stage' => 'authority_review',
            'metadata' => [
                'requirements' => [
                    'required_approvals' => ['environment'],
                ],
            ],
        ]);

        DB::table('application_authority_approvals')->insert([
            'application_id' => $applicationOne->getKey(),
            'authority_code' => 'heritage',
            'entity_id' => $targetEntity->getKey(),
            'approval_routing_rule_id' => $staleRule->getKey(),
            'status' => 'approved',
            'created_at' => now()->subDays(120),
            'updated_at' => now()->subDays(120),
        ]);

        ApplicationAuthorityApproval::query()->create([
            'application_id' => $applicationTwo->getKey(),
            'authority_code' => 'environment',
            'entity_id' => $targetEntity->getKey(),
            'approval_routing_rule_id' => $recentRule->getKey(),
            'status' => 'approved',
        ]);

        $this->assertDatabaseHas('application_authority_approvals', [
            'authority_code' => 'heritage',
            'approval_routing_rule_id' => $staleRule->getKey(),
        ]);
        $this->assertDatabaseHas('application_authority_approvals', [
            'authority_code' => 'environment',
            'approval_routing_rule_id' => $recentRule->getKey(),
        ]);

        $response = $this->actingAs($admin)->get(route('admin.approval-routing.index', [
            'cleanup' => 'all',
        ]));

        $response
            ->assertOk()
            ->assertSee('approval-routing-cleanup-table', false)
            ->assertSeeText('Cleanup Review')
            ->assertSeeText('Cleanup unused rule')
            ->assertSeeText('Cleanup stale rule')
            ->assertSeeText('Unused active rule')
            ->assertSeeText('Stale active rule');
    }

    public function test_index_displays_last_changed_signals_for_rules(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $targetEntity = Entity::query()->where('code', 'greater-amman-municipality')->firstOrFail();

        $this->actingAs($admin)->post(route('admin.approval-routing.store'), [
            'name' => 'Audit visibility rule',
            'request_type' => 'application',
            'approval_code' => 'municipalities',
            'target_entity_id' => $targetEntity->getKey(),
            'priority' => 55,
            'is_active' => '1',
            'conditions' => [
                'project_nationalities' => ['jordanian'],
                'work_categories' => ['feature_film'],
                'release_methods' => ['cinema'],
            ],
        ]);

        $response = $this->actingAs($admin)->get(route('admin.approval-routing.index'));

        $response
            ->assertOk()
            ->assertSee('approval-routing-audit-table', false)
            ->assertSee('approval-routing-rules-table', false)
            ->assertSeeText('Last changed by')
            ->assertSeeText('Last changed at')
            ->assertSeeText('Last change')
            ->assertSeeText(__('app.admin.approval_routing.audit_actions.created'))
            ->assertSeeText('Audit visibility rule')
            ->assertSeeText($admin->displayName());
    }

    public function test_index_can_filter_rules_by_last_change_action_and_editor(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $targetEntity = Entity::query()->where('code', 'greater-amman-municipality')->firstOrFail();
        $secondAdmin = $this->createAdminUser([
            'name' => 'Routing Auditor',
            'username' => 'routing-auditor',
            'email' => 'routing-auditor@example.com',
            'phone' => '0798888000',
        ]);

        $this->actingAs($admin)->post(route('admin.approval-routing.store'), [
            'name' => 'Filter target rule',
            'request_type' => 'application',
            'approval_code' => 'municipalities',
            'target_entity_id' => $targetEntity->getKey(),
            'priority' => 55,
            'is_active' => '1',
            'conditions' => [
                'project_nationalities' => ['jordanian'],
                'work_categories' => ['feature_film'],
                'release_methods' => ['cinema'],
            ],
        ]);

        $this->actingAs($admin)->post(route('admin.approval-routing.store'), [
            'name' => 'Other unchanged rule',
            'request_type' => 'application',
            'approval_code' => 'environment',
            'target_entity_id' => $targetEntity->getKey(),
            'priority' => 65,
            'is_active' => '1',
            'conditions' => [
                'project_nationalities' => ['international'],
                'work_categories' => ['documentary'],
                'release_methods' => ['festival'],
            ],
        ]);

        $rule = ApprovalRoutingRule::query()->where('name', 'Filter target rule')->firstOrFail();

        $this->actingAs($secondAdmin)->post(route('admin.approval-routing.update', $rule), [
            'name' => 'Filter target rule',
            'request_type' => 'application',
            'approval_code' => 'municipalities',
            'target_entity_id' => $targetEntity->getKey(),
            'priority' => 25,
            'is_active' => '1',
            'conditions' => [
                'project_nationalities' => ['jordanian'],
                'work_categories' => ['feature_film'],
                'release_methods' => ['cinema'],
            ],
        ]);

        $response = $this->actingAs($admin)->get(route('admin.approval-routing.index', [
            'last_action' => 'updated',
            'last_changed_by_user_id' => $secondAdmin->getKey(),
        ]));

        $content = $response->getContent();
        $mainTableOffset = strrpos($content, '<table class="table mb-0 approval-routing-table approval-routing-rules-table">');
        $this->assertNotFalse($mainTableOffset);
        $mainTableHtml = substr($content, (int) $mainTableOffset);

        $response
            ->assertOk()
            ->assertSee('approval-routing-rules-table', false)
            ->assertSeeText('Filter target rule')
            ->assertSeeText('Routing Auditor')
            ->assertSeeText('Updated');

        $this->assertStringContainsString('Filter target rule', $mainTableHtml);
        $this->assertStringNotContainsString('Other unchanged rule', $mainTableHtml);
    }

    public function test_preview_endpoint_returns_matching_applications_for_current_rule_inputs(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        [, $entity] = $this->createApplicantContext();
        $targetEntity = Entity::query()->where('code', 'greater-amman-municipality')->firstOrFail();

        Application::query()->create([
            'code' => 'REQ-10001',
            'entity_id' => $entity->getKey(),
            'submitted_by_user_id' => $admin->getKey(),
            'project_name' => 'Preview Match',
            'project_nationality' => 'jordanian',
            'work_category' => 'feature_film',
            'release_method' => 'cinema',
            'planned_start_date' => '2026-05-01',
            'planned_end_date' => '2026-05-10',
            'project_summary' => 'Matched by preview',
            'status' => 'submitted',
            'current_stage' => 'authority_review',
            'metadata' => [
                'requirements' => [
                    'required_approvals' => ['public_security'],
                ],
            ],
        ]);

        Application::query()->create([
            'code' => 'REQ-10002',
            'entity_id' => $entity->getKey(),
            'submitted_by_user_id' => $admin->getKey(),
            'project_name' => 'Preview Mismatch',
            'project_nationality' => 'jordanian',
            'work_category' => 'feature_film',
            'release_method' => 'festival',
            'planned_start_date' => '2026-05-01',
            'planned_end_date' => '2026-05-10',
            'project_summary' => 'Should not match preview',
            'status' => 'submitted',
            'current_stage' => 'authority_review',
            'metadata' => [
                'requirements' => [
                    'required_approvals' => ['public_security'],
                ],
            ],
        ]);

        $response = $this->actingAs($admin)->post(route('admin.approval-routing.preview'), [
            'approval_code' => 'public_security',
            'target_entity_id' => $targetEntity->getKey(),
            'conditions' => [
                'project_nationalities' => ['jordanian'],
                'work_categories' => ['feature_film'],
                'release_methods' => ['cinema'],
            ],
        ]);

        $response->assertOk();
        $html = (string) data_get($response->json(), 'html');

        $this->assertStringContainsString('Preview Match', $html);
        $this->assertStringNotContainsString('Preview Mismatch', $html);
        $this->assertStringContainsString('Impact Preview', $html);
        $this->assertStringContainsString('approval-routing-preview-table', $html);
    }

    public function test_preview_endpoint_lists_overlapping_active_rules(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        $targetEntity = Entity::query()->where('code', 'greater-amman-municipality')->firstOrFail();

        ApprovalRoutingRule::query()->create([
            'name' => 'Broad municipalities safety rule',
            'request_type' => 'application',
            'approval_code' => 'municipalities',
            'target_entity_id' => $targetEntity->getKey(),
            'conditions' => [
                'project_nationalities' => [],
                'work_categories' => ['feature_film', 'documentary'],
                'release_methods' => [],
            ],
            'priority' => 20,
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->post(route('admin.approval-routing.preview'), [
            'approval_code' => 'municipalities',
            'target_entity_id' => $targetEntity->getKey(),
            'conditions' => [
                'project_nationalities' => ['jordanian'],
                'work_categories' => ['feature_film'],
                'release_methods' => ['cinema'],
            ],
        ]);

        $response->assertOk();
        $html = (string) data_get($response->json(), 'html');

        $this->assertStringContainsString('Broad municipalities safety rule', $html);
        $this->assertStringContainsString('Existing rule is broader than this proposal.', $html);
        $this->assertStringContainsString('Same target authority', $html);
    }

    public function test_simulator_page_shows_resolved_routes_for_selected_application(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        [$applicant, $entity] = $this->createApplicantContext();
        $targetEntity = Entity::query()->where('code', 'greater-amman-municipality')->firstOrFail();

        ApprovalRoutingRule::query()->create([
            'name' => 'Municipal cinema route',
            'request_type' => 'application',
            'approval_code' => 'municipalities',
            'target_entity_id' => $targetEntity->getKey(),
            'conditions' => [
                'project_nationalities' => ['jordanian'],
                'work_categories' => ['feature_film'],
                'release_methods' => ['cinema'],
            ],
            'priority' => 15,
            'is_active' => true,
        ]);

        $application = Application::query()->create([
            'code' => 'REQ-20001',
            'entity_id' => $entity->getKey(),
            'submitted_by_user_id' => $applicant->getKey(),
            'project_name' => 'Simulator Match',
            'project_nationality' => 'jordanian',
            'work_category' => 'feature_film',
            'release_method' => 'cinema',
            'planned_start_date' => '2026-06-01',
            'planned_end_date' => '2026-06-10',
            'project_summary' => 'For routing simulation.',
            'status' => 'submitted',
            'current_stage' => 'authority_review',
            'metadata' => [
                'requirements' => [
                    'required_approvals' => ['municipalities'],
                ],
            ],
        ]);

        $response = $this->actingAs($admin)->get(route('admin.approval-routing.simulator', [
            'application_id' => $application->getKey(),
        ]));

        $response
            ->assertOk()
            ->assertSee('approval-routing-simulator-layout', false)
            ->assertSee('approval-routing-simulator-route-table', false)
            ->assertSeeText('Simulator Match')
            ->assertSeeText('Municipal cinema route')
            ->assertSeeText($targetEntity->displayName())
            ->assertSeeText('Active routing rule');
    }

    public function test_simulator_page_can_compare_current_routes_with_unsaved_draft_rule(): void
    {
        $this->refreshApplicationWithLocale('en');
        $this->seed(AccessControlSeeder::class);

        $admin = User::query()->where('email', 'superadmin@rfc.local')->firstOrFail();
        [$applicant, $entity] = $this->createApplicantContext();
        $draftTargetEntity = Entity::query()->where('code', 'greater-amman-municipality')->firstOrFail();

        $application = Application::query()->create([
            'code' => 'REQ-30001',
            'entity_id' => $entity->getKey(),
            'submitted_by_user_id' => $applicant->getKey(),
            'project_name' => 'Draft Compare Match',
            'project_nationality' => 'jordanian',
            'work_category' => 'feature_film',
            'release_method' => 'cinema',
            'planned_start_date' => '2026-06-01',
            'planned_end_date' => '2026-06-10',
            'project_summary' => 'For draft comparison.',
            'status' => 'submitted',
            'current_stage' => 'authority_review',
            'metadata' => [
                'requirements' => [
                    'required_approvals' => ['public_security'],
                ],
            ],
        ]);

        $response = $this->actingAs($admin)->get(route('admin.approval-routing.simulator', [
            'application_id' => $application->getKey(),
            'draft' => [
                'name' => 'Draft municipal route',
                'approval_code' => 'public_security',
                'target_entity_id' => $draftTargetEntity->getKey(),
                'priority' => 5,
                'conditions' => [
                    'project_nationalities' => ['jordanian'],
                    'work_categories' => ['feature_film'],
                    'release_methods' => ['cinema'],
                ],
            ],
        ]));

        $response
            ->assertOk()
            ->assertSee('approval-routing-simulator-layout', false)
            ->assertSee('approval-routing-simulator-route-table', false)
            ->assertSee('approval-routing-simulator-change-table', false)
            ->assertSeeText('Current Routing Result')
            ->assertSeeText('With Draft Rule')
            ->assertSeeText('Draft municipal route')
            ->assertSeeText($draftTargetEntity->displayName())
            ->assertSeeText('Draft rule')
            ->assertSeeText('Added route');
    }

    /**
     * @param  array<string, mixed>  $userOverrides
     * @return array{0: User, 1: Entity}
     */
    private function createAuthorityContextForEntity(string $entityCode, array $userOverrides = []): array
    {
        $entity = Entity::query()->where('code', $entityCode)->firstOrFail();

        $user = User::query()->create(array_merge([
            'name' => 'Authority Reviewer',
            'username' => 'authority-reviewer-'.$entityCode,
            'email' => $entityCode.'@example.com',
            'phone' => '079'.str_pad((string) (abs(crc32($entityCode)) % 10000000), 7, '0', STR_PAD_LEFT),
            'status' => 'active',
            'password' => Hash::make('Authority@123'),
        ], $userOverrides));

        $user->entities()->attach($entity->getKey(), [
            'is_primary' => true,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        app(PermissionRegistrar::class)->setPermissionsTeamId($entity->getKey());
        $user->assignRole('authority_approver');
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);

        return [$user, $entity];
    }

    /**
     * @param  array<string, mixed>  $userOverrides
     * @param  array<string, mixed>  $entityOverrides
     * @return array{0: User, 1: Entity}
     */
    private function createApplicantContext(array $userOverrides = [], array $entityOverrides = []): array
    {
        $group = Group::query()->where('code', 'organizations')->firstOrFail();

        $user = User::query()->create(array_merge([
            'name' => 'Applicant Owner',
            'username' => 'applicant-owner',
            'email' => 'applicant-owner@example.com',
            'phone' => '0793333000',
            'status' => 'active',
            'registration_type' => 'company',
            'password' => Hash::make('Applicant@123'),
        ], $userOverrides));

        $entity = Entity::query()->create(array_merge([
            'group_id' => $group->getKey(),
            'name_en' => 'Applicant Studio',
            'name_ar' => 'Applicant Studio',
            'registration_no' => 'ORG-100',
            'email' => 'studio@applicant.test',
            'phone' => '0793333111',
            'status' => 'active',
            'registration_type' => 'company',
            'metadata' => [
                'address' => 'Amman, Jordan',
            ],
        ], $entityOverrides));

        $user->entities()->attach($entity->getKey(), [
            'is_primary' => true,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        app(PermissionRegistrar::class)->setPermissionsTeamId($entity->getKey());
        $user->assignRole('applicant_owner');
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);

        return [$user, $entity];
    }

    /**
     * @param  array<string, mixed>  $userOverrides
     */
    private function createAdminUser(array $userOverrides = []): User
    {
        $adminEntity = Entity::query()->where('code', 'platform-administration')->firstOrFail();

        $user = User::query()->create(array_merge([
            'name' => 'Secondary Admin',
            'username' => 'secondary-admin',
            'email' => 'secondary-admin@example.com',
            'phone' => '0797777000',
            'status' => 'active',
            'password' => Hash::make('Admin@12345'),
        ], $userOverrides));

        $user->entities()->attach($adminEntity->getKey(), [
            'job_title' => 'Platform Admin',
            'is_primary' => true,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        app(PermissionRegistrar::class)->setPermissionsTeamId($adminEntity->getKey());
        $user->assignRole(Role::query()->where('name', 'super_admin')->whereNull('entity_id')->firstOrFail());
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    private function syncAuthorityApprovals(Application $application): void
    {
        $approvals = app(ApplicationAuthorityApprovalSyncService::class)->sync($application);

        $application->forceFill([
            'status' => 'under_review',
            'current_stage' => $approvals->isNotEmpty() ? 'authority_review' : 'final_decision',
        ])->save();

        $notificationService = app(AuthorityApprovalNotificationService::class);
        $approvals->each(fn ($approval): int => $notificationService->notifyRecipientsForApproval($approval));

        $application->refresh();
    }

    private function applicationPayload(array $overrides = []): array
    {
        return array_merge([
            'project_name' => 'Desert Dreams',
            'project_nationality' => 'jordanian',
            'project_nationalities' => ['jordanian'],
            'work_category' => 'feature_film',
            'release_method' => 'cinema',
            'planned_start_date' => '2026-05-02',
            'planned_end_date' => '2026-05-10',
            'schedule_phases' => [
                'preparation' => ['start_date' => '2026-04-20', 'end_date' => '2026-04-30'],
                'wrap' => ['start_date' => '2026-05-11', 'end_date' => '2026-05-12'],
                'post_production' => ['start_date' => '2026-05-13', 'end_date' => '2026-06-01'],
            ],
            'estimated_crew_count' => 35,
            'estimated_budget' => 120000,
            'project_summary' => 'A feature film production in Wadi Rum.',
            'producer_name' => 'Local Producer',
            'production_company_name' => 'Studio One',
            'contact_address' => 'Amman',
            'contact_phone' => '065555555',
            'contact_mobile' => '0791111111',
            'contact_fax' => '065555556',
            'contact_email' => 'producer@example.com',
            'liaison_name' => 'Liaison Person',
            'liaison_position' => 'Coordinator',
            'liaison_email' => 'liaison@example.com',
            'liaison_mobile' => '0792222222',
            'director_name' => 'Director Name',
            'director_nationality' => 'jordanian',
            'director_email' => 'director@example.com',
            'director_profile_url' => 'https://example.com/director',
            'international_producer_name' => 'Global Partner',
            'international_producer_nationality' => 'non_jordanian',
            'international_producer_company' => 'Global Films',
            'required_approvals' => ['public_security'],
            'safety_guidelines_acknowledged' => '1',
            'production_terms_accepted' => '1',
            'work_content_summary_synopsis' => $this->arabicWorkContentSummary(),
            'work_content_summary_confirmed' => '1',
            'supporting_notes' => 'Need desert location and crowd management support.',
        ], $overrides);
    }

    private function arabicWorkContentSummary(): string
    {
        return trim(str_repeat('هذا ملخص عربي طويل يصف محتوى العمل والإنتاج والمشاهد المطلوبة بطريقة واضحة ومباشرة. ', 65));
    }
}
