@php
    $pictureAction = route('admin.entities.registration-logo.update', $entity);
    $pictureVersion = \App\Support\EntityLogo::version($entity);
@endphp
<div class="card-footer" id="registration-picture">
    <label for="applicant-picture" class="fw-semibold">{{ __('app.admin.entities.profile_picture') }}</label>
    <div class="small text-muted mb-2" id="applicant-picture-help">
        {{ __('app.admin.entities.shared_picture') }} {{ __('app.auth.logo_help') }}
    </div>
    <div class="d-flex align-items-start gap-2 flex-wrap">
        <form method="POST" action="{{ $pictureAction }}" enctype="multipart/form-data" class="d-flex flex-wrap gap-2 flex-grow-1">
            @csrf
            <input type="hidden" name="picture_action" value="replace">
            <input type="hidden" name="logo_version" value="{{ $pictureVersion }}">
            <input type="file" id="applicant-picture" name="logo" required accept="image/png,.png"
                   aria-describedby="applicant-picture-help" class="form-control applicant-picture-file">
            <button class="btn btn-primary" type="submit">
                {{ $hasRegistrationLogo ? __('app.admin.entities.replace_picture') : __('app.admin.entities.add_picture') }}
            </button>
        </form>
        @if ($hasRegistrationLogo)
            <details>
                <summary class="btn btn-outline-danger">{{ __('app.admin.entities.remove_picture') }}</summary>
                <form method="POST" action="{{ $pictureAction }}" class="mt-2">
                    @csrf
                    <input type="hidden" name="picture_action" value="remove">
                    <input type="hidden" name="logo_version" value="{{ $pictureVersion }}">
                    <p class="small mb-2">{{ __('app.admin.entities.remove_picture_prompt') }}</p>
                    <button class="btn btn-danger" type="submit">{{ __('app.admin.entities.confirm_remove_picture') }}</button>
                </form>
            </details>
        @endif
    </div>
</div>
