<?php

namespace Tests\Fixtures;

final class AmmanGovernor
{
    public const FORM = [
        'event_type' => 'Filming',
        'subject' => 'Example shoot',
        'organizer' => 'Example Studio',
        'organizer_number' => '123456789',
        'role' => 'organizer',
        'national_id' => '0123456789',
        'phone' => '0790000000',
        'previous' => 'no',
        'confirmed' => '1',
    ];

    public const HOURS = ['amman_start' => '08:00', 'amman_end' => '18:00'];
}
