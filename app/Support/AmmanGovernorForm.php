<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

final class AmmanGovernorForm
{
    public static function required(array $locations): bool
    {
        return collect($locations)->containsStrict('governorate', 'amman');
    }

    public static function rules(Request $request): array
    {
        $locations = (array) $request->input('filming_locations', []);
        if (! self::required($locations)) {
            return [];
        }

        $venue = 'exclude_unless:filming_locations.*.governorate,amman';

        return [
            'amman_governor' => ['required', 'array'],
            'amman_governor.event_type' => ['required', 'string', 'max:150'],
            'amman_governor.subject' => ['required', 'string', 'max:255'],
            'amman_governor.organizer' => ['required', 'string', 'max:255'],
            'amman_governor.organizer_number' => ['nullable', 'string', 'max:30'],
            'amman_governor.role' => ['required', Rule::in(['organizer', 'sponsor'])],
            'amman_governor.national_id' => ['required', 'string', 'regex:/^[0-9]{10}$/D'],
            'amman_governor.phone' => ['required', 'string', 'max:21', 'regex:/^\+?[0-9](?:[ -]?[0-9]){6,14}$/D'],
            'amman_governor.previous' => ['required', Rule::in(['yes', 'no'])],
            'amman_governor.last_date' => ['exclude_unless:amman_governor.previous,yes', 'required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'amman_governor.confirmed' => ['accepted'],
            'filming_locations.*.venue_number' => [$venue, 'nullable', 'string', 'max:30'],
            'filming_locations.*.amman_start' => [$venue, 'required', 'date_format:H:i'],
            'filming_locations.*.amman_end' => [
                $venue, 'required', 'date_format:H:i',
                static function (string $attribute, mixed $value, \Closure $fail) use ($locations): void {
                    $row = $locations[explode('.', $attribute)[1]] ?? [];
                    $start = $row['amman_start'] ?? null;
                    if (is_string($start) && is_string($value) && $value <= $start
                        && filled($row['start_date'] ?? null) && $row['start_date'] === ($row['end_date'] ?? null)) {
                        $fail(__('app.applications.amman_governor.time_error'));
                    }
                },
            ],
        ];
    }

    public static function snapshot(array $validated, array $locations, array $existingAnnex, User $signer): array
    {
        if (! self::required($locations)) {
            return [];
        }

        $data = Arr::only($validated['amman_governor'], [
            'event_type', 'subject', 'organizer', 'organizer_number', 'role', 'national_id', 'phone', 'previous', 'last_date',
        ]);

        $form = [
            ...$data,
            'confirmed' => true,
            'applicant_name' => $signer->displayName(),
            'signed_by' => $signer->getKey(),
        ];

        // Saving an unrelated annex should not re-date an unchanged declaration.
        $previous = $existingAnnex['amman_governor'] ?? [];
        $unchanged = Arr::except($previous, 'signed_at') == $form
            && self::venues($existingAnnex['filming_locations'] ?? []) === self::venues($locations);

        $form['signed_at'] = $unchanged && filled($previous['signed_at'] ?? null)
            ? $previous['signed_at']
            : now()->toDateTimeString();

        return $form;
    }

    private static function venues(array $locations): array
    {
        return collect($locations)->whereStrict('governorate', 'amman')
            ->map(fn (array $row) => Arr::only($row, [
                'location_name', 'venue_number', 'start_date', 'end_date', 'amman_start', 'amman_end',
            ]))->values()->all();
    }
}
