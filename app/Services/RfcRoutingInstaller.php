<?php

namespace App\Services;

use App\Models\ApprovalRoutingRule;
use App\Models\Entity;
use App\Models\FilmingLocationType;
use App\Models\Governorate;
use App\Models\Group;
use App\Support\RfcRouting;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class RfcRoutingInstaller
{
    private const TYPES = [
        'dams' => ['السدود', 'Dams'],
        'government_schools' => ['مدارس حكومية ومرافقها', 'Government schools and facilities'],
        'private_schools' => ['مدارس خاصة', 'Private schools'],
        'government_universities' => ['جامعات حكومية ومرافقها', 'Government universities and facilities'],
        'private_universities' => ['جامعات خاصة', 'Private universities'],
        'government_hospitals' => ['مستشفيات حكومية ومرافقها', 'Government hospitals and facilities'],
        'courts' => ['المحاكم ومرافقها', 'Courts and facilities'],
        'youth_centers' => ['مراكز شبابية تابعة لوزارة الشباب', 'Ministry of Youth centres'],
        'railway' => ['سكة أو قطار', 'Railway or train'],
    ];

    /** @param list<string> $names */
    public function installDefaults(array $names): array
    {
        return DB::transaction(function () use ($names) {
            $legacy = ApprovalRoutingRule::where('request_type', 'application')->where('is_active', true)
                ->whereIn('name', $names)->lockForUpdate()->get();

            return $this->install($legacy);
        });
    }

    /** Archive only a previously reviewed set of active rules, retaining historical references. */
    public function replaceReviewedRules(string $expectedHash): array
    {
        return DB::transaction(function () use ($expectedHash) {
            $active = ApprovalRoutingRule::where('is_active', true)->orderBy('id')->lockForUpdate()->get();
            if (! hash_equals($expectedHash, hash('sha256', $active->map->getAttributes()->toJson()))) {
                throw new RuntimeException('Routing changed since review. No rules have been replaced.');
            }

            $result = $this->install($active);
            $expected = count(RfcRouting::productionRules()) + count(RfcRouting::scoutingRules());
            if ($result['created'] !== $expected || ApprovalRoutingRule::where('is_active', true)->count() !== $expected) {
                throw new RuntimeException('A routing rule already exists or the installed set is incomplete.');
            }

            return $result;
        });
    }

    private function install(Collection $legacy): array
    {
        $definitions = ['application' => RfcRouting::productionRules(), 'scouting' => RfcRouting::scoutingRules()];

        $group = Group::where('code', 'authorities')->firstOrFail();
        Entity::firstOrCreate(['code' => 'amman-governor'], [
            'group_id' => $group->id, 'name_en' => 'Governor of Amman',
            'name_ar' => 'محافظ العاصمة', 'status' => 'active',
        ]);
        $authorities = Entity::where('group_id', $group->id)->where('status', 'active')->pluck('id', 'code');
        $areas = Governorate::active()->pluck('id', 'code');
        if (! $areas->has('amman')) {
            throw new RuntimeException('Missing Amman governorate');
        }
        foreach (self::TYPES as $code => [$ar, $en]) {
            FilmingLocationType::firstOrCreate(['code' => $code], [
                'name_ar' => $ar, 'name_en' => $en, 'is_active' => true, 'sort_order' => 180,
            ]);
        }

        // Nationwide coverage. Keep existing governorate links.
        foreach (['valleys', 'reserves', ...array_keys(self::TYPES)] as $code) {
            FilmingLocationType::active()->where('code', $code)->firstOrFail()->governorates()
                ->syncWithoutDetaching($areas->values()->all());
        }

        foreach ($legacy as $rule) {
            $before = $rule->toArray();
            $rule->update(['is_active' => false]);
            $this->auditRule($rule, $before);
        }

        $created = 0;
        foreach ($definitions as $type => $rules) {
            foreach ($rules as $entry) {
                [$entity, $code, $flags] = $entry;
                $target = $authorities->get($entity) ?? throw new RuntimeException('Missing active authority: '.$entity);
                $name = __('app.applications.required_approval_options.'.$code, [], 'ar');
                if ($code === RfcRouting::NOTICE) {
                    $name = 'الأمن العام للعلم';
                } elseif ($code === 'interior') {
                    $name .= in_array('location_type_syrian_refugee_camps', $flags, true) ? ' للمخيمات السورية' : ' للمتطلبات الأمنية';
                }
                $rule = ApprovalRoutingRule::firstOrCreate([
                    'request_type' => $type,
                    'name' => 'RFC - '.$name,
                    'target_entity_id' => $target,
                ], [
                    'approval_code' => $code,
                    'conditions' => isset($entry[3]) ? ['governorates' => [$entry[3]]] : ['annex_flags' => $flags],
                    'priority' => $code === RfcRouting::NOTICE ? 900 : 100,
                    'is_active' => true,
                ]);
                if ($rule->wasRecentlyCreated) {
                    $created++;
                    $this->auditRule($rule);
                }
            }
        }

        return ['created' => $created, 'retired' => $legacy->count()];
    }

    private function auditRule(ApprovalRoutingRule $rule, ?array $before = null): void
    {
        $rule->audits()->create([
            'rule_name' => $rule->name, 'action' => $before ? 'deactivated' : 'created',
            'old_values' => $before, 'new_values' => $rule->toArray(),
        ]);
    }
}
