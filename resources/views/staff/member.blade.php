@extends('layouts.admin-dashboard', ['title' => __('staff.members'), 'breadcrumb' => __('staff.members')])

@section('content')
    <a href="{{ route('rfc.staff.index') }}">{{ __('staff.members') }}</a>
    <h1 class="h3 mt-2">{{ $record ? __('staff.edit').' · '.$record->username : __('app.admin.users.create_title') }}</h1>
    <p>{{ $record ? __('staff.locked') : __('staff.setup') }}</p>
    <div class="card col-xl-9">
        <form class="card-body row g-3" method="POST" action="{{ $record ? route('rfc.staff.update', $record->id) : route('rfc.staff.store') }}">
            @csrf
            @php
                $fields = ['name'=>'app.admin.users.name', 'job_title'=>'app.admin.entities.member_job_title'];
                if (! $record) {
                    $fields += ['username'=>'app.auth.username', 'email'=>'app.auth.email', 'national_id'=>'app.auth.national_id','phone'=>'app.auth.mobile_number'];
                }
            @endphp
            @foreach ($fields as $field => $label)
                <div class="col-md-6">
                    <label class="form-label" for="{{ $field }}">{{ __($label) }}</label>
                    <input class="form-control" name="{{ $field }}" id="{{ $field }}"
                        type="{{ $field === 'email' ? 'email' : 'text' }}" maxlength="255"
                        value="{{ old($field, $field === 'job_title' ? $record?->entities->first()?->pivot->job_title : $record?->$field) }}"
                        @required($field !== 'job_title')
                        @if ($field === 'phone') dir="ltr" inputmode="tel" pattern="9627[0-9]{8}" placeholder="9627XXXXXXXX" @endif
                        @if ($field === 'username') dir="ltr" placeholder="first.last" @endif
                        @if ($field === 'national_id') dir="ltr" inputmode="numeric" pattern="[0-9]{10}" @endif>
                </div>
            @endforeach
            <div class="col-md-6">
                <label class="form-label" for="role">{{ __('staff.role') }}</label>
                <select class="form-select" id="role" name="role" required>
                    <option value="">{{ __('app.admin.select_placeholder') }}</option>
                    @foreach ($roles as $role)
                        <option value="{{ $role }}" @selected(old('role', $roles[$record?->staff_role_id] ?? '') === $role)>{{ __('app.roles.'.$role) }}</option>
                    @endforeach
                </select>
            </div>
            @if ($record)
                <div class="col-md-6">
                    <label class="form-label" for="status">{{ __('staff.status') }}</label>
                    <select class="form-select" id="status" name="status" required>
                        @foreach (['active','inactive'] as $status)
                            <option value="{{ $status }}" @selected(old('status', $record->status) === $status)>{{ __('staff.'.$status) }}</option>
                        @endforeach
                    </select>
                </div>
            @endif
            <div class="col-12"><button class="btn btn-primary">{{ $record ? __('staff.save') : __('app.admin.users.create_action') }}</button></div>
        </form>
    </div>
@endsection
