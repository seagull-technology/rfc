<?php

namespace App\Support;

final class RfcRouting
{
    public const NOTICE = 'information_only';

    // RFC must identify the regulated items before these can be selected automatically.
    public const REVIEW_ONLY = [
        'jordan-standards-and-metrology-organization' => 'standards',
        'ministry-of-agriculture' => 'agriculture',
        'ministry-of-energy-and-mineral-resources' => 'energy',
        'energy-and-minerals-regulatory-commission' => 'energy_regulator',
    ];

    /** Additional site information can coexist with a location type, e.g. an archaeological site in Wadi Rum. */
    public const SITES = [
        'municipality' => 'amman',
        'aqaba_city' => 'aqaba',
        'wadi_rum' => 'aqaba',
        'aqaba_zone' => 'aqaba',
        'aqaba_development' => 'aqaba',
        'port_development' => 'aqaba',
        'port_operations' => 'aqaba',
        'petra_region' => 'maan',
        'conservation' => null,
        'awqaf' => null,
        'hejaz' => null,
        'culture' => null,
        'youth' => null,
        'works' => null,
        'water' => null,
        'heritage_revival' => null,
    ];

    public static function siteFlags(array $location): array
    {
        $flags = [];
        foreach ((array) ($location['site_scopes'] ?? []) as $key) {
            if (! is_string($key) || ! array_key_exists($key, self::SITES)) {
                continue;
            }
            $area = self::SITES[$key];
            if (! $area || $area === ($location['governorate'] ?? null)) {
                $flags[] = 'site_'.$key;
            }
        }

        return $flags;
    }

    /** Grouped by recipient, using stable codes rather than database IDs. */
    public static function productionRules(): array
    {
        return [
            ['public-security-directorate', self::NOTICE, ['all_productions']],
            ['public-security-directorate', 'public_security', [
                'special_requirement_road_closures', 'special_requirement_police_presence',
                'special_requirement_special_effects', 'special_requirement_weapons', 'public_security_support',
            ]],
            ['ministry-of-interior', 'interior', [
                'public_security_support', 'military_support', 'special_requirement_road_closures',
                'special_requirement_police_presence', 'special_requirement_armed_forces',
                'special_requirement_special_effects', 'special_requirement_weapons',
                'imported_equipment_category_hazardous_material', 'imported_equipment_category_military_wardrobe',
                'imported_equipment_category_pyrotechnics', 'imported_equipment_category_weapons',
                'imported_equipment_category_weapons_fake_deactivated',
            ]],
            ['ministry-of-interior', 'interior', ['location_type_syrian_refugee_camps']],
            ['amman-governor', 'capital_governor', [], 'amman'],
            ['military-media-directorate', 'military_border', [
                'military_support', 'special_requirement_armed_forces', 'location_type_border_areas',
            ]],
            ['department-of-antiquities', 'heritage', ['location_type_archaeological_sites']],
            ['jordan-valley-authority', 'jordan_valley', ['location_type_dams', 'location_type_valleys']],
            ['aqaba-special-economic-zone-authority', 'aqaba_zone', ['site_aqaba_city', 'site_wadi_rum', 'site_aqaba_zone']],
            ['petra-development-and-tourism-region-authority', 'petra_region', ['location_type_petra', 'site_petra_region']],
            ['greater-amman-municipality', 'municipalities', ['site_municipality']],
            ['jordan-customs', 'customs', ['imported_equipment_shipping_method_shipping', 'foreign_crew_luggage']],
            ['royal-society-for-the-conservation-of-nature', 'conservation', ['location_type_reserves', 'site_conservation']],
            ['ministry-of-awqaf', 'awqaf', ['site_awqaf']],
            ['ministry-of-education', 'education', ['location_type_government_schools']],
            ['ministry-of-higher-education', 'higher_education', ['location_type_government_universities']],
            ['jordan-food-and-drug-administration', 'food_drug', [
                'imported_equipment_category_chemicals', 'imported_equipment_category_fake_blood',
                'imported_equipment_category_food_beverage', 'imported_equipment_category_makeup',
            ]],
            ['hejaz-jordan-railway', 'hejaz', ['site_hejaz']],
            ['department-of-palestinian-affairs', 'palestinian_affairs', ['location_type_palestinian_refugee_camps']],
            ['telecommunications-regulatory-commission', 'telecom', [
                'imported_equipment_category_camera_equipment', 'imported_equipment_category_communication',
                'imported_equipment_category_electronics', 'imported_equipment_category_sound_equipment',
                'imported_equipment_category_walkies', 'imported_equipment_category_wireless_equipment',
            ]],
            ['ministry-of-health', 'health', ['location_type_government_hospitals']],
            ['ministry-of-culture', 'culture', ['site_culture']],
            ['ministry-of-justice', 'justice', ['location_type_courts']],
            ['ministry-of-youth', 'youth', ['location_type_youth_centers', 'site_youth']],
            ['ministry-of-public-works-and-housing', 'works', ['site_works']],
            ['ministry-of-water-and-irrigation', 'water', ['site_water']],
            ['aqaba-development-corporation', 'aqaba_development', ['site_aqaba_development']],
            ['aqaba-ports-development-corporation', 'port_development', ['site_port_development']],
            ['aqaba-port-operation-company', 'port_operations', ['site_port_operations']],
            ['jordanian-company-for-heritage-revival', 'heritage_revival', ['site_heritage_revival']],
        ];
    }

    public static function scoutingRules(): array
    {
        return [
            ['military-media-directorate', 'military_border', ['location_type_border_areas']],
            ['jordan-valley-authority', 'jordan_valley', ['location_type_dams', 'location_type_valleys']],
        ];
    }
}
