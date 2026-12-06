@extends('layouts.admin-dashboard', ['title' => __('staff.members'), 'breadcrumb' => __('staff.members')])

@section('content')
    <div class="d-flex align-items-center justify-content-between flex-wrap gap-3 mb-2">
        <h1 class="h3 m-0">{{ __('staff.members') }}</h1>
        <a class="btn btn-primary" href="{{ route('rfc.staff.create') }}">{{ __('app.admin.users.create_action') }}</a>
    </div>
    <p class="mb-4">{{ __('staff.scope') }}</p>
    <div class="card p-3">
        @if ($members->isEmpty())
            <p class="m-0 p-2">{{ __('staff.empty') }}</p>
        @else
            <div class="table-responsive">
                <table class="table align-middle">
                    <thead><tr>
                        <th>{{ __('app.admin.users.name') }}</th><th>{{ __('app.auth.username') }}</th>
                        <th>{{ __('staff.role') }}</th><th>{{ __('staff.status') }}</th><th>{{ __('staff.edit') }}</th>
                    </tr></thead>
                    <tbody>
                    @foreach ($members as $member)
                        <tr>
                            <td>{{ $member->name }}</td><td><bdi>{{ $member->username }}</bdi></td>
                            <td>{{ __('app.roles.'.$roles[$member->staff_role_id]) }}</td>
                            <td>{{ __('staff.'.$member->status) }}</td>
                            <td><a href="{{ route('rfc.staff.edit', $member->id) }}">{{ __('staff.edit') }}</a></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            {{ $members->links('pagination::bootstrap-5') }}
        @endif
    </div>
@endsection
