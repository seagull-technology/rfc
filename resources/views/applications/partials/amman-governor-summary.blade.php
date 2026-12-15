@php
    $labels = __('app.applications.amman_governor');
    $gov = $annex['amman_governor'];
    $venues = collect($annex['filming_locations'])->whereStrict('governorate', 'amman');
@endphp
<div class="text-break">
    <table class="table table-bordered">
        <tbody>
            @foreach (['event_type', 'subject', 'organizer', 'organizer_number', 'role'] as $field)
                <tr>
                    <th scope="row">{{ $labels[$field] }}</th>
                    <td>{{ $field === 'role' ? $labels[$gov['role'] === 'organizer' ? 'host' : 'sponsor'] : ($gov[$field] ?? '—') }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    <h6>{{ $labels['venues'] }}</h6>
    <div class="table-responsive">
        <table class="table table-bordered">
            <thead>
                <tr>
                    @foreach (['location', 'venue_number', 'start_date', 'end_date', 'amman_start', 'amman_end'] as $field)
                        <th>{{ $labels[$field] }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach ($venues as $venue)
                    <tr>
                        @foreach (['location_name', 'venue_number', 'start_date', 'end_date', 'amman_start', 'amman_end'] as $field)
                            <td><bdi>{{ $venue[$field] ?? '—' }}</bdi></td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <table class="table table-bordered">
        <tbody>
            @foreach (['applicant_name', 'national_id', 'phone'] as $field)
                <tr><th scope="row">{{ $labels[$field] }}</th><td><bdi>{{ $gov[$field] }}</bdi></td></tr>
            @endforeach
            <tr><th scope="row">{{ $labels['previous'] }}</th><td>{{ $labels[$gov['previous']] }}</td></tr>
            @if ($gov['previous'] === 'yes')
                <tr><th scope="row">{{ $labels['last_date'] }}</th><td>{{ $gov['last_date'] }}</td></tr>
            @endif
            <tr><th scope="row">{{ $labels['signed_at'] }}</th><td>{{ substr($gov['signed_at'], 0, 10) }}</td></tr>
            <tr><th scope="row">{{ $labels['signature'] }}</th><td>{{ $gov['applicant_name'] }}</td></tr>
        </tbody>
    </table>
    @include('applications.partials.amman-governor-checklist')
    <div class="border rounded p-3 pb-5">{{ $labels['notes'] }}</div>
</div>
