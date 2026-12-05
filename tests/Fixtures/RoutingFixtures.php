<?php

namespace Tests\Fixtures;

use App\Models\ApprovalRoutingRule;
use App\Models\Entity;
use App\Models\FormLookupOption;
use App\Support\ApplicationWorkflowRegistry;
use Illuminate\Support\Facades\DB;

final class RoutingFixtures
{
    public function create(): void
    {
        if (! app()->environment('testing') || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new \LogicException('Routing fixtures require an in-memory test database.');
        }

        config(['application_workflow' => require __DIR__.'/approval_map.php']);
        $this->seedLocationSupportRequirementAssignments();

        foreach (array_keys(ApplicationWorkflowRegistry::approvalAuthorityMap()) as $approvalCode) {
            foreach (ApplicationWorkflowRegistry::approvalAuthorityEntriesForApproval((string) $approvalCode) as $entry) {
                $entity = Entity::query()->where('code', $entry['entity_code'])->first();

                if (! $entity) {
                    continue;
                }

                ApprovalRoutingRule::query()->updateOrCreate(
                    [
                        'request_type' => 'application',
                        'approval_code' => $approvalCode,
                        'target_entity_id' => $entity->getKey(),
                        'name' => $entry['name'],
                    ],
                    [
                        'conditions' => $entry['conditions'],
                        'priority' => $entry['priority'],
                        'is_active' => true,
                    ],
                );
            }
        }
    }

    private function seedLocationSupportRequirementAssignments(): void
    {
        $assignments = [
            'public-security-directorate' => [
                'road_closures',
                'police_presence',
                'regular_aerial_filming',
                'drone_filming',
                'special_effects',
                'construction_work',
                'animals',
                'weapons',
                'other',
            ],
            'military-media-directorate' => [
                'armed_forces',
                'regular_aerial_filming',
                'drone_filming',
                'special_effects',
                'weapons',
                'other',
            ],
        ];

        $entities = Entity::query()
            ->whereIn('code', array_keys($assignments))
            ->get()
            ->keyBy('code');
        $requirements = FormLookupOption::query()
            ->ofType(FormLookupOption::TYPE_SPECIAL_LOCATION_REQUIREMENT)
            ->get()
            ->keyBy('code');

        foreach ($assignments as $entityCode => $requirementCodes) {
            $entity = $entities->get($entityCode);

            if (! $entity) {
                continue;
            }

            $entity->locationSupportRequirements()->syncWithoutDetaching(
                collect($requirementCodes)
                    ->map(fn (string $code): ?int => $requirements->get($code)?->getKey())
                    ->filter()
                    ->values()
                    ->all(),
            );
        }
    }
}
