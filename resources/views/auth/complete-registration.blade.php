@extends('layouts.auth', ['title' => __('app.dashboard.complete_registration_title')])

@push('styles')
    @include('auth.partials.registration-styles')
@endpush

@section('content')
    <div class="wrapper">
        <section class="sign-in-page registration-auth-page auth-visual-page">
            <div class="container">
                <div class="justify-content-center align-items-center height-self-center row">
                    <div class="align-self-center col-12">
                        <div class="sign-user_card registration-card registration-card-wide auth-visual-card">
                            <a class="registration-logo-link" href="{{ route('login') }}">
                                <img class="img-fluid logo registration-logo" src="{{ asset('images/rfc-logo-white.png') }}" alt="{{ config('app.name') }}">
                            </a>
                            <div class="sign-in-page-data registration-page-data">
                                <div class="sign-in-from w-100 m-auto">
                                    @include('auth.partials.alerts')

                                    <div class="registration-header">
                                        @if ($registrationType === 'student')
                                            <h1 class="registration-title">{{ __('app.dashboard.registration_status_title') }}</h1>
                                            <p class="registration-subtitle">{{ $entity->localizedStatus() }}</p>
                                        @else
                                            <h1 class="registration-title">{{ __('app.dashboard.complete_registration_title') }}</h1>
                                            <p class="registration-subtitle">{{ __('app.dashboard.complete_registration_intro') }}</p>
                                        @endif
                                    </div>

                                    <div class="alert alert-warning registration-alert mb-4">
                                        <strong>{{ __('app.dashboard.review_notes') }}</strong>
                                        <div class="mt-2 text-break">{!! nl2br(e(data_get($entity->metadata, 'review.note', __('app.dashboard.no_review_notes')))) !!}</div>
                                    </div>

                                    @if ($registrationType !== 'student')
                                    <form class="registration-form-panel" method="POST" action="{{ $isSignedLinkFlow ? request()->fullUrl() : route('registration.completion.update') }}" enctype="multipart/form-data">
                                        @csrf

                                        <div class="row">
                                            <div class="col-md-12">
                                                <div class="mb-3">
                                                    <label class="form-label">{{ __('app.auth.entity_name_labels.'.$registrationType) }}</label>
                                                    <input type="text" name="entity_name" class="form-control @error('entity_name') is-invalid @enderror" value="{{ old('entity_name', $entity->displayName()) }}" required>
                                                    @error('entity_name')
                                                        <div class="invalid-feedback d-block">{{ $message }}</div>
                                                    @enderror
                                                </div>
                                            </div>

                                            <div class="col-md-6">
                                                <div class="mb-3">
                                                    <label class="form-label">{{ __('app.auth.registration_number_labels.'.$registrationType) }}</label>
                                                    <input type="text" name="registration_number" class="form-control @error('registration_number') is-invalid @enderror" value="{{ $entity->isImmutableRegistrationIdentityField('registration_no') ? $entity->registration_no : old('registration_number', $entity->registration_no) }}" @readonly($entity->isImmutableRegistrationIdentityField('registration_no')) required>
                                                    @if ($entity->isImmutableRegistrationIdentityField('registration_no'))
                                                        <div class="form-text">{{ __('app.auth.registration_identity_locked') }}</div>
                                                    @endif
                                                    @error('registration_number')
                                                        <div class="invalid-feedback d-block">{{ $message }}</div>
                                                    @enderror
                                                </div>
                                            </div>

                                            <div class="col-md-6">
                                                <div class="mb-3">
                                                    <label class="form-label">{{ __('app.auth.email') }}</label>
                                                    <input type="email" name="email" class="form-control @error('email') is-invalid @enderror" value="{{ old('email', $entity->email ?: $user->email) }}" required>
                                                    @error('email')
                                                        <div class="invalid-feedback d-block">{{ $message }}</div>
                                                    @enderror
                                                </div>
                                            </div>

                                            <div class="col-md-6">
                                                <div class="mb-3">
                                                    <label class="form-label">{{ __('app.auth.mobile_number') }}</label>
                                                    <input type="text" name="phone" class="form-control @error('phone') is-invalid @enderror" value="{{ old('phone', $entity->phone ?: $user->phone) }}" required>
                                                    @error('phone')
                                                        <div class="invalid-feedback d-block">{{ $message }}</div>
                                                    @enderror
                                                </div>
                                            </div>

                                            <div class="col-md-6">
                                                <div class="mb-3">
                                                    <label class="form-label">{{ __('app.auth.address_labels.'.$registrationType) }}</label>
                                                    <input type="text" name="address" class="form-control @error('address') is-invalid @enderror" value="{{ old('address', data_get($entity->metadata, 'address')) }}" required>
                                                    @error('address')
                                                        <div class="invalid-feedback d-block">{{ $message }}</div>
                                                    @enderror
                                                </div>
                                            </div>

                                            <div class="col-md-12">
                                                <div class="mb-3">
                                                    <label class="form-label">{{ __('app.auth.description_labels.'.$registrationType) }}</label>
                                                    <textarea name="description" class="form-control @error('description') is-invalid @enderror" rows="6">{{ old('description', data_get($entity->metadata, 'description')) }}</textarea>
                                                    @error('description')
                                                        <div class="invalid-feedback d-block">{{ $message }}</div>
                                                    @enderror
                                                </div>
                                            </div>

                                            <div class="col-md-12">
                                                <div class="mb-3">
                                                    <label for="registration-document" class="form-label custom-file-input">{{ __('app.dashboard.replace_registration_document') }}</label>
                                                    <input class="form-control @error('registration_document') is-invalid @enderror" type="file" id="registration-document" name="registration_document">
                                                    @error('registration_document')
                                                        <div class="invalid-feedback d-block">{{ $message }}</div>
                                                    @enderror
                                                    <div class="form-text">{{ data_get($entity->metadata, 'registration_document_name', __('app.dashboard.not_available')) }}</div>
                                                </div>
                                            </div>

                                            <div class="col-md-12">
                                                <div class="mb-3">
                                                    <label for="registration-logo" class="form-label custom-file-input">{{ __('app.dashboard.replace_registration_logo') }}</label>
                                                    <input class="form-control @error('logo') is-invalid @enderror" type="file" id="registration-logo" name="logo" accept="image/png">
                                                    @error('logo')
                                                        <div class="invalid-feedback d-block">{{ $message }}</div>
                                                    @enderror
                                                    <div class="form-text">{{ data_get($entity->metadata, 'logo_name', __('app.auth.logo_help')) }}</div>
                                                </div>
                                            </div>
                                        </div>

                                        <div class="registration-actions">
                                            <button type="submit" class="btn btn-danger">{{ __('app.dashboard.submit_completion') }}</button>
                                            <a href="{{ $isSignedLinkFlow ? route('login') : route('dashboard') }}" class="btn btn-outline-secondary">{{ $isSignedLinkFlow ? __('app.dashboard.back_to_login') : __('app.dashboard.back_to_status') }}</a>
                                        </div>
                                    </form>
                                    @endif
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </div>
@endsection
