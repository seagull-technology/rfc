<?php

namespace App\Services;

use App\Models\Application;
use App\Models\ApprovalRoutingRule;
use App\Models\Entity;
use App\Models\FormLookupOption;
use App\Support\ApplicationWorkflowRegistry;
use App\Support\ApprovalRoutingConditionLabels;
use App\Support\LocationSupportRequirements;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class ApprovalRoutingService
{
    public const GENERAL_FLAGS = ['work_content_confirmed', 'cast_crew', 'safety_guidelines'];

    /**
     * @return Collection<int, array{approval_code:string,target_entity_id:int|null,approval_routing_rule_id:int|null}>
     */
    public function routesForApplication(Application $application): Collection
    {
        return $this->explainRoutesForApplication($application)
            ->map(fn (array $route): array => [
                'approval_code' => $route['approval_code'],
                'target_entity_id' => $route['target_entity_id'],
                'approval_routing_rule_id' => $route['approval_routing_rule_id'],
            ]);
    }

    /**
     * @return Collection<int, array{approval_code:string,approval_label:string,target_entity_id:int|null,target_entity_name:?string,conditions:array<string, mixed>}>
     */
    public function applicationRoutingPreviewRules(): Collection
    {
        return ApprovalRoutingRule::query()
            ->with('targetEntity.group')
            ->where('request_type', 'application')
            ->where('is_active', true)
            ->orderBy('priority')
            ->orderBy('id')
            ->get()
            ->map(fn (ApprovalRoutingRule $rule): array => [
                'approval_code' => (string) $rule->approval_code,
                'approval_label' => __('app.applications.required_approval_options.'.((string) $rule->approval_code)),
                'target_entity_id' => $rule->target_entity_id,
                'target_entity_name' => $rule->targetEntity?->displayName(),
                'target_entity_code' => $rule->targetEntity?->code,
                'conditions' => (array) ($rule->conditions ?? []),
            ])
            ->values();
    }

    /**
     * @param  array{name:?string,approval_code:string,target_entity_id:int|null,target_entity_name:?string,priority:int,conditions:array<string, array<int, string>>}|null  $draftRule
     * @return Collection<int, array{approval_code:string,target_entity_id:int|null,approval_routing_rule_id:int|null,rule_name:?string,priority:?int,source:string,target_entity_name:?string}>
     */
    public function explainRoutesForApplication(Application $application, ?array $draftRule = null): Collection
    {
        $activeRules = ApprovalRoutingRule::query()
            ->with('targetEntity.group')
            ->where('request_type', 'application')
            ->where('is_active', true)
            ->orderBy('priority')
            ->orderBy('id')
            ->get();

        $signals = $this->signals($application);
        $matchingActiveRules = $activeRules
            ->filter(fn (ApprovalRoutingRule $rule): bool => $this->matchesSignals($rule->conditions ?? [], $signals))
            ->values();

        $requiredApprovals = $matchingActiveRules
            ->pluck('approval_code')
            ->filter(fn ($value): bool => filled($value))
            ->map(fn ($value): string => (string) $value)
            ->unique()
            ->values();

        if ($draftRule && $this->matchesSignals($draftRule['conditions'], $signals)) {
            $requiredApprovals = $requiredApprovals
                ->push((string) $draftRule['approval_code'])
                ->unique()
                ->values();
        }

        $rules = $matchingActiveRules
            ->groupBy('approval_code');

        $configuredRoutes = $requiredApprovals
            ->flatMap(function (string $approvalCode) use ($signals, $rules, $draftRule): Collection {
                $matchingRules = collect($rules->get($approvalCode, []))
                    ->map(fn (ApprovalRoutingRule $rule): array => [
                        'approval_code' => $approvalCode,
                        'target_entity_id' => $rule->target_entity_id,
                        'approval_routing_rule_id' => $rule->getKey(),
                        'rule_name' => $rule->name,
                        'priority' => (int) $rule->priority,
                        'source' => 'rule',
                        'reasons' => $this->reasons($rule->conditions, $signals),
                        'target_entity_name' => $rule->targetEntity?->displayName(),
                    ])
                    ->values();

                if (
                    $draftRule
                    && $draftRule['approval_code'] === $approvalCode
                    && $this->matchesSignals($draftRule['conditions'], $signals)
                ) {
                    $matchingRules->push([
                        'approval_code' => $approvalCode,
                        'target_entity_id' => $draftRule['target_entity_id'],
                        'approval_routing_rule_id' => null,
                        'rule_name' => $draftRule['name'],
                        'priority' => $draftRule['priority'],
                        'source' => 'draft',
                        'reasons' => $this->reasons($draftRule['conditions'], $signals),
                        'target_entity_name' => $draftRule['target_entity_name'],
                    ]);
                }

                if ($matchingRules->isNotEmpty()) {
                    return $matchingRules
                        ->sortBy(fn (array $route): int => (((int) ($route['priority'] ?? 9999)) * 10) + ($route['source'] === 'draft' ? 0 : 1))
                        ->values();
                }

                return $this->fallbackRoutesForApproval($approvalCode);
            })
            ->unique(fn (array $route): string => $route['approval_code'].'|'.($route['target_entity_id'] ?? 'none'))
            ->values();

        $targetedEntityIds = $configuredRoutes
            ->pluck('target_entity_id')
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->unique();
        $locationSupportRoutes = $this->locationSupportEntityRoutes($application)
            ->reject(fn (array $route): bool => $targetedEntityIds->contains((int) $route['target_entity_id']));

        return $configuredRoutes
            ->concat($locationSupportRoutes)
            ->unique(fn (array $route): string => $route['approval_code'].'|'.($route['target_entity_id'] ?? 'none'))
            ->values();
    }

    /** RFC decisions are scoped to one application. The simulator still shows the automatic rules. */
    public function letterRoutes(Application $application): Collection
    {
        $choices = (array) data_get($application->metadata, 'requirements.recipient_choices', []);
        $routes = $this->explainRoutesForApplication($application)
            ->reject(fn (array $route) => ($choices[$route['target_entity_id']] ?? null) === 'exclude')
            ->unique('target_entity_id')->values();

        $manual = array_keys(array_filter($choices, fn ($choice) => $choice === 'include'));
        $missing = array_diff($manual, $routes->pluck('target_entity_id')->all());
        if ($missing) {
            foreach ($this->availableAuthorities()->whereKey($missing)->get() as $entity) {
                $routes->push([
                    'approval_code' => $entity->authorityApprovalCodes()[0] ?? 'manual__'.$entity->getKey(),
                    'target_entity_id' => $entity->getKey(),
                    'target_entity_name' => $entity->displayName(),
                    'approval_routing_rule_id' => null,
                    'source' => 'manual',
                    'reasons' => [__('app.routing.manual')],
                ]);
            }
        }

        return $routes;
    }

    public function availableAuthorities(): Builder
    {
        return Entity::query()->where('status', 'active')
            ->whereHas('group', fn ($query) => $query->where('code', 'authorities'));
    }

    public function withLetterTargets(array $metadata, Collection $targets): array
    {
        data_set($metadata, 'requirements.required_approvals',
            $targets->pluck('approval_code')->filter()->unique()->values()->all());
        data_set($metadata, 'requirements.official_book_targets',
            $targets->map(fn (array $target) => array_intersect_key($target, array_flip([
                'approval_code', 'target_entity_id', 'target_entity_name',
            ])))->values()->all());

        return $metadata;
    }

    public function matchesRule(ApprovalRoutingRule $rule, Application $application): bool
    {
        return $this->matchesConditions((array) ($rule->conditions ?? []), $application);
    }

    /**
     * @param  array<string, mixed>  $conditions
     */
    public function matchesConditions(array $conditions, Application $application): bool
    {
        return $this->matchesSignals($conditions, $this->signals($application));
    }

    private function signals(Application $application): array
    {
        return [
            'project_nationalities' => $this->projectNationalityConditionValues($application->projectNationalityCodes()),
            'work_categories' => array_filter([(string) $application->work_category]),
            'release_methods' => array_filter([(string) $application->release_method]),
            'annex_flags' => $this->annexFlagsForApplication($application),
            'governorates' => $this->governoratesForApplication($application),
        ];
    }

    public static function specificOrGeneral(array $flags): array
    {
        // Routine paperwork must never substitute for a specific trigger.
        return array_values(array_diff($flags, self::GENERAL_FLAGS) ?: $flags);
    }

    private function matchesSignals(array $conditions, array $signals): bool
    {
        $configured = false;
        foreach ($signals as $key => $actual) {
            $wanted = array_filter((array) ($conditions[$key] ?? []), 'filled');
            if (! $wanted) {
                continue;
            }
            $configured = true;
            if ($key === 'annex_flags') {
                if (data_get($conditions, 'annex_match.0') === 'all') {
                    if (array_diff($wanted, $actual)) {
                        return false;
                    }

                    continue;
                }
                $wanted = self::specificOrGeneral($wanted);
            }
            if (! array_intersect($wanted, $actual)) {
                return false;
            }
        }

        return $configured;
    }

    private function reasons(array $conditions, array $signals): array
    {
        $labels = [];
        foreach ($signals as $key => $actual) {
            $wanted = (array) ($conditions[$key] ?? []);
            if ($key === 'annex_flags' && data_get($conditions, 'annex_match.0') !== 'all') {
                $wanted = self::specificOrGeneral($wanted);
            }
            foreach (array_intersect($wanted, $actual) as $match) {
                $labels[] = ApprovalRoutingConditionLabels::label($key, $match);
            }
        }

        return $labels;
    }

    /**
     * @return array<int, string>
     */
    private function projectNationalityConditionValues(string|array|null $value): array
    {
        $codes = collect((array) $value)
            ->filter(fn ($code): bool => filled($code))
            ->map(fn ($code): string => (string) $code)
            ->values();

        if ($codes->isEmpty()) {
            return [];
        }

        $values = $codes->all();

        foreach ($codes as $code) {
            if (! in_array($code, ['jordanian', 'international'], true)) {
                $values[] = 'international';
            }
        }

        return array_values(array_unique($values));
    }

    /**
     * @return array<int, string>
     */
    private function annexFlagsForApplication(Application $application): array
    {
        $annex = (array) data_get($application->metadata ?? [], 'annex', []);
        $flags = [];

        if ((bool) data_get($annex, 'work_content_summary.confirmed')) {
            $flags[] = 'work_content_confirmed';
        }

        if ($this->hasFilledRows(data_get($annex, 'filming_locations', []))) {
            $flags[] = 'filming_locations';

            $flags = array_merge($flags, collect((array) data_get($annex, 'filming_locations', []))
                ->pluck('location_type')
                ->filter(fn ($value): bool => filled($value))
                ->map(fn ($value): string => 'location_type_'.((string) $value))
                ->all());
        }

        if ($this->hasFilledRows(data_get($annex, 'cast_crew', []))) {
            $flags[] = 'cast_crew';
        }

        $specialLocationRequirements = (array) data_get($annex, 'special_location_requirements', []);
        $locationRowSpecialRequirements = collect((array) data_get($annex, 'filming_locations', []))
            ->flatMap(fn ($row): array => (array) data_get($row, 'special_requirements', []))
            ->filter(fn ($value): bool => filled($value))
            ->map(fn ($value): string => (string) $value)
            ->unique()
            ->values();

        if ($this->hasFilledRows($specialLocationRequirements) || $locationRowSpecialRequirements->isNotEmpty()) {
            $flags[] = 'special_location_requirements';

            $flags = array_merge($flags, collect($specialLocationRequirements)
                ->filter(fn ($row): bool => is_array($row) && $this->hasFilledValues($row))
                ->keys()
                ->merge($locationRowSpecialRequirements)
                ->filter(fn ($value): bool => filled($value))
                ->unique()
                ->map(fn ($value): string => 'special_requirement_'.((string) $value))
                ->all());
        }

        if (
            (bool) data_get($annex, 'safety_guidelines.acknowledged')
            || filled(data_get($annex, 'safety_guidelines.notes'))
        ) {
            $flags[] = 'safety_guidelines';
        }

        if ($this->hasFilledRows(data_get($annex, 'imported_equipment', [])) || $this->hasFilledRows(data_get($annex, 'equipment_travelers', []))) {
            $flags[] = 'imported_equipment';

            $importedEquipmentRows = data_get($annex, 'imported_equipment', []);
            $flags = array_merge(
                $flags,
                $this->formLookupFlagsForRows(
                    $importedEquipmentRows,
                    'classification',
                    'imported_equipment_category_',
                    FormLookupOption::TYPE_EQUIPMENT_CATEGORY,
                ),
                $this->formLookupFlagsForRows(
                    $importedEquipmentRows,
                    'shipping_method',
                    'imported_equipment_shipping_method_',
                    FormLookupOption::TYPE_EQUIPMENT_SHIPPING_METHOD,
                ),
                $this->formLookupFlagsForRows(
                    $importedEquipmentRows,
                    'entry_point',
                    'imported_equipment_entry_point_',
                    FormLookupOption::TYPE_EQUIPMENT_ENTRY_POINT,
                ),
                $this->formLookupFlagsForRows(
                    $importedEquipmentRows,
                    'customs_center',
                    'imported_equipment_entry_point_',
                    FormLookupOption::TYPE_EQUIPMENT_ENTRY_POINT,
                ),
            );
        }

        if ($this->hasFilledRows(data_get($annex, 'public_security_support', []))) {
            $flags[] = 'public_security_support';
        }

        if ($this->hasFilledRows(data_get($annex, 'military_support', []))) {
            $flags[] = 'military_support';
        }

        if ($this->hasFilledValues((array) data_get($annex, 'airport_filming', []))) {
            $flags[] = 'airport_filming';
            $flags = array_merge($flags, $this->formLookupFlagsForValue(
                data_get($annex, 'airport_filming.airport_name'),
                'airport_filming_airport_',
                FormLookupOption::TYPE_AIRPORT,
            ));
        }

        if ($this->hasFilledRows(data_get($annex, 'governmental_scenes', []))) {
            $flags[] = 'governmental_scenes';
        }

        return array_values(array_unique($flags));
    }

    /**
     * @return array<int, string>
     */
    private function governoratesForApplication(Application $application): array
    {
        return collect((array) data_get($application->metadata ?? [], 'annex.filming_locations', []))
            ->pluck('governorate')
            ->filter(fn ($value): bool => filled($value))
            ->map(fn ($value): string => (string) $value)
            ->unique()
            ->values()
            ->all();
    }

    private function hasFilledRows(mixed $rows): bool
    {
        return collect((array) $rows)
            ->contains(fn ($row): bool => is_array($row) && $this->hasFilledValues($row));
    }

    /**
     * @return array<int, string>
     */
    private function formLookupFlagsForRows(mixed $rows, string $field, string $flagPrefix, string $lookupType): array
    {
        return collect((array) $rows)
            ->filter(fn ($row): bool => is_array($row))
            ->pluck($field)
            ->flatMap(fn ($value): array => $this->formLookupFlagsForValue($value, $flagPrefix, $lookupType))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private function formLookupFlagsForValue(mixed $value, string $flagPrefix, string $lookupType): array
    {
        return collect(FormLookupOption::codesForValue($lookupType, $value))
            ->map(fn (string $code): string => $flagPrefix.$code)
            ->all();
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function hasFilledValues(array $values): bool
    {
        return collect($values)
            ->contains(fn ($value): bool => filled($value));
    }

    /**
     * @return Collection<int, array{approval_code:string,target_entity_id:int|null,approval_routing_rule_id:int|null,rule_name:?string,priority:?int,source:string,target_entity_name:?string}>
     */
    private function fallbackRoutesForApproval(string $approvalCode): Collection
    {
        $entityCodes = ApplicationWorkflowRegistry::entityCodesForApproval($approvalCode);

        if ($entityCodes === []) {
            return collect([[
                'approval_code' => $approvalCode,
                'target_entity_id' => null,
                'approval_routing_rule_id' => null,
                'rule_name' => null,
                'priority' => null,
                'source' => 'fallback',
                'target_entity_name' => null,
            ]]);
        }

        $entities = Entity::query()
            ->whereIn('code', $entityCodes)
            ->get(['id', 'name_en', 'name_ar'])
            ->values();

        if ($entities->isEmpty()) {
            return collect([[
                'approval_code' => $approvalCode,
                'target_entity_id' => null,
                'approval_routing_rule_id' => null,
                'rule_name' => null,
                'priority' => null,
                'source' => 'fallback',
                'target_entity_name' => null,
            ]]);
        }

        return $entities->map(fn (Entity $entity): array => [
            'approval_code' => $approvalCode,
            'target_entity_id' => $entity->getKey(),
            'approval_routing_rule_id' => null,
            'rule_name' => null,
            'priority' => null,
            'source' => 'fallback',
            'target_entity_name' => $entity->displayName(),
        ]);
    }

    /**
     * Route selected filming-location support requirements directly to their configured authorities.
     *
     * @return Collection<int, array{approval_code:string,target_entity_id:int,approval_routing_rule_id:null,rule_name:null,priority:null,source:string,target_entity_name:string}>
     */
    private function locationSupportEntityRoutes(Application $application): Collection
    {
        $authorityCodes = collect((array) data_get($application->metadata ?? [], 'annex.location_support_requirements', []))
            ->filter(fn ($row): bool => is_array($row) && filled(data_get($row, 'requirement')))
            ->pluck('authority')
            ->map(fn ($code): ?string => LocationSupportRequirements::normalizeAuthorityCode($code))
            ->filter()
            ->unique()
            ->values();

        if ($authorityCodes->isEmpty()) {
            return collect();
        }

        return Entity::query()
            ->whereIn('code', $authorityCodes->all())
            ->where('status', 'active')
            ->whereHas('group', fn ($query) => $query->where('code', 'authorities'))
            ->orderBy('id')
            ->get(['id', 'code', 'name_en', 'name_ar'])
            ->map(fn (Entity $entity): array => [
                'approval_code' => 'location_support__'.$entity->code,
                'target_entity_id' => $entity->getKey(),
                'approval_routing_rule_id' => null,
                'rule_name' => null,
                'priority' => null,
                'source' => 'location_support',
                'reasons' => [__('app.routing.location_support')],
                'target_entity_name' => $entity->displayName(),
            ])
            ->values();
    }
}
