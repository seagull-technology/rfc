@extends('layouts.admin-dashboard', ['title' => __('staff.profile'), 'breadcrumb' => __('staff.profile')])

@section('content')
    <h1 class="h3 mb-4">{{ __('staff.profile') }}</h1>
    <div class="row">
        <div class="col-xl-7">
            <form class="card" action="{{ route('staff.profile.update') }}" method="POST" enctype="multipart/form-data">
                @csrf
                <div class="card-body">
                    @php($hasPhoto = Storage::disk('local')->exists($user->staffPhotoPath()))
                    <div class="d-flex align-items-center gap-3 flex-wrap mb-4">
                        <img class="rounded-circle border" width="80" height="80" alt="{{ __('staff.photo') }}"
                            src="{{ $hasPhoto ? route('staff.profile.image') : asset('images/logo.svg') }}">
                        <div>
                            <h2 class="h5 mb-1">{{ $user->displayName() }}</h2>
                            <span>{{ $user->primaryEntity()->displayName() }}</span>
                        </div>
                    </div>
                    <label for="photo" class="form-label">{{ __('staff.photo') }}</label>
                    <input type="file" class="form-control" id="photo" name="photo" accept="image/png,image/jpeg" aria-describedby="photo-hint">
                    <p id="photo-hint" class="small mt-2">{{ __('staff.photo_hint') }}</p>
                    @if ($hasPhoto)
                        <label class="d-block mb-3"><input type="checkbox" name="remove_photo" value="1"> {{ __('staff.remove') }}</label>
                    @endif
                    <label class="form-label" for="name">{{ __('app.admin.users.name') }}</label>
                    <input class="form-control mb-3" id="name" name="name" value="{{ old('name', $user->name) }}" required maxlength="255">
                    <dl class="row mb-1">
                        @foreach (['username'=>'username','email'=>'email','phone'=>'mobile_number'] as $field => $label)
                            <dt class="col-sm-4">{{ __('app.auth.'.$label) }}</dt>
                            <dd class="col-sm-8 text-break"><bdi>{{ $user->$field }}</bdi></dd>
                        @endforeach
                    </dl>
                    <p class="small">{{ __('staff.locked') }}</p>
                    <button class="btn btn-primary">{{ __('staff.save') }}</button>
                </div>
            </form>
        </div>
        <div class="col-xl-5">
            <form class="card" action="{{ route('staff.profile.password') }}" method="POST">
                @csrf
                <div class="card-body">
                    <h2 class="h5">{{ __('staff.password') }}</h2>
                    <p class="small">{{ __('staff.password_hint') }}</p>
                    @foreach (['current_password'=>'staff.current_password','password'=>'staff.new_password','password_confirmation'=>'app.auth.confirm_password'] as $field => $label)
                        <label class="form-label" for="{{ $field }}">{{ __($label) }}</label>
                        <input class="form-control mb-3" id="{{ $field }}" name="{{ $field }}" type="password" required
                            autocomplete="{{ $field === 'current_password' ? 'current-password' : 'new-password' }}">
                    @endforeach
                    <button class="btn btn-outline-primary">{{ __('staff.password') }}</button>
                </div>
            </form>
        </div>
    </div>
@endsection
