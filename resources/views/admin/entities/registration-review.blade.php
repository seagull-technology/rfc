@php
    $reminder = $registration->canUpdateCompletionNote();
    $dialogId = 'registration-review-'.$registration->getKey();
    $revision = $registration->registrationReviewVersion();
    $previousNote = data_get($registration->metadata, 'review.note', '');
    $canRetry = $errors->has('note') && old('review_version') === $revision;
@endphp
<div class="d-flex gap-2 align-items-center flex-wrap" data-registration-actions>
    @if ($reminder || ! $quick)
        <button type="button" class="btn btn-danger" data-review-open="" aria-haspopup="dialog" aria-controls="{{ $dialogId }}">
            <i class="ph ph-pencil-simple me-1" aria-hidden="true"></i>
            {{ __('app.admin.entities.'.($reminder ? 'completion_edit' : 'review_title')) }}
        </button>
    @else
        @foreach (['approve' => 'success', 'needs_completion' => 'warning', 'reject' => 'danger'] as $choice => $color)
            @if ($choice !== 'approve' || data_get($registration->metadata, 'company_name_source') !== 'applicant')
                <button type="button" class="btn btn-sm btn-outline-{{ $color }}" data-review-open="{{ $choice }}" aria-haspopup="dialog" aria-controls="{{ $dialogId }}">
                    {{ __('app.admin.entities.quick_'.$choice.'_action') }}
                </button>
            @endif
        @endforeach
    @endif
    <dialog class="registration-review-dialog" id="{{ $dialogId }}" aria-labelledby="{{ $dialogId }}-title" @if ($canRetry) data-review-retry @endif>
        <form method="POST" action="{{ route($reminder ? 'admin.entities.completion-note' : 'admin.entities.review', $registration) }}">
            @csrf
            <input type="hidden" name="review_version" value="{{ $revision }}">
            <div class="d-flex align-items-start justify-content-between gap-3 mb-4">
                <div>
                    <h3 class="h5 mb-1" id="{{ $dialogId }}-title">{{ __('app.admin.entities.'.($reminder ? 'completion_edit' : 'review_title')) }}</h3>
                    <div class="text-muted text-break">{{ $registration->displayName() }}</div>
                </div>
                <button type="button" class="btn p-1 fs-4 lh-1" data-review-close aria-label="{{ __('app.close') }}"><span aria-hidden="true">×</span></button>
            </div>
            @if (! $reminder)
                <label for="{{ $dialogId }}-decision" class="form-label">{{ __('app.admin.entities.review_decision') }}</label>
                <select class="form-select mb-3" name="decision" id="{{ $dialogId }}-decision" required>
                    <option value="">{{ __('app.admin.select_placeholder') }}</option>
                    @foreach (['approve' => 'review_actions.approve', 'needs_completion' => 'send_completion', 'reject' => 'send_rejection'] as $key => $submit)
                        <option value="{{ $key }}" data-submit="{{ __('app.admin.entities.'.$submit) }}" @selected($canRetry && old('decision') === $key)>{{ __('app.admin.entities.review_actions.'.$key) }}</option>
                    @endforeach
                </select>
                @if (data_get($registration->metadata, 'company_name_source') === 'applicant')
                    <div data-name-check hidden>
                        <label class="alert alert-warning d-block">
                            <input type="checkbox" name="company_name_checked" value="1" disabled>
                            {{ __('app.auth.company_name_check') }}
                        </label>
                    </div>
                @endif
            @else
                <p class="mb-3">{{ __('app.admin.entities.completion_waiting') }}</p>
            @endif
            <label class="form-label" for="{{ $dialogId }}-note">
                {{ __('app.admin.entities.review_note') }} <span class="text-danger" data-note-required aria-hidden="true">*</span>
            </label>
            <textarea id="{{ $dialogId }}-note" name="note" class="form-control" dir="auto" rows="5" maxlength="2000" required
                      data-completion="{{ __('app.admin.entities.note_completion') }}" data-rejection="{{ __('app.admin.entities.note_rejection') }}"
                      data-optional="{{ __('app.admin.entities.note_optional') }}" data-invalid="{{ __('app.admin.entities.note_required') }}"
                      aria-describedby="{{ $dialogId }}-hint">{{ $canRetry ? old('note') : ($reminder ? $previousNote : '') }}</textarea>
            <div class="form-text" id="{{ $dialogId }}-hint">{{ __('app.admin.entities.note_visible') }}</div>
            @if ($canRetry)
                <div class="text-danger mt-2" role="alert">{{ $errors->first('note') }}</div>
            @endif
            <div class="d-flex flex-wrap justify-content-end gap-2 mt-4">
                <button type="button" class="btn btn-outline-primary" data-review-close>{{ __('app.applications.submit_confirm_cancel') }}</button>
                <button type="submit" class="btn btn-danger">{{ __('app.admin.entities.'.($reminder ? 'completion_send' : 'review_submit')) }}</button>
            </div>
        </form>
    </dialog>
</div>

@once
    @push('styles')
        <style nonce="{{ $cspNonce ?? '' }}">
            .registration-review-dialog {
                position: fixed; margin: auto; width: min(34rem, 94vw); max-height: 90vh;
                border: 0; border-radius: 14px; padding: clamp(1rem, 4vw, 1.75rem);
                background: var(--bs-body-bg, #fff); color: var(--bs-body-color, #272727);
                box-shadow: 0 12px 48px #0003; text-align: start; white-space: normal;
                font-size: 1rem; font-weight: 400; line-height: 1.5;
            }
            .registration-review-dialog::backdrop { background: rgba(15, 21, 30, .52); }
            .registration-review-dialog textarea.form-control { height: auto; min-height: 8rem; resize: vertical; }
            .registration-review-dialog .btn { white-space: normal; }
            .registration-review-dialog [data-review-close] { color: inherit; }
            .registration-review-dialog .btn-outline-primary:hover { color: #fff; }
        </style>
    @endpush
    @push('scripts')
        <script nonce="{{ $cspNonce ?? '' }}">
            (() => {
                function configure(dialog) {
                    const decision = dialog.querySelector('select[name="decision"]');
                    const choice = decision ? decision.value : 'needs_completion';
                    const note = dialog.querySelector('textarea');
                    const submit = dialog.querySelector('[type="submit"]');
                    const check = dialog.querySelector('[data-name-check]');
                    note.required = choice === 'needs_completion' || choice === 'reject';
                    dialog.querySelector('[data-note-required]').hidden = !note.required;
                    note.placeholder = choice === 'reject' ? note.dataset.rejection
                        : note.required ? note.dataset.completion : note.dataset.optional;
                    const validate = () => note.setCustomValidity(
                        note.required && !/[^\s\p{Cf}]/u.test(note.value) ? note.dataset.invalid : ''
                    );
                    note.oninput = validate;
                    validate();
                    if (check) {
                        check.hidden = choice !== 'approve';
                        const box = check.querySelector('input');
                        box.disabled = check.hidden;
                        box.required = !check.hidden;
                        if (check.hidden) box.checked = false;
                    }
                    if (decision) {
                        submit.disabled = !choice;
                        submit.textContent = decision.selectedOptions[0]?.dataset.submit || submit.dataset.default;
                    }
                }

                function openReview(dialog, choice) {
                    const form = dialog.querySelector('form');
                    const decision = form.querySelector('select');
                    const submit = form.querySelector('[type="submit"]');
                    submit.dataset.default ||= submit.textContent;
                    form.reset();
                    if (decision && choice !== undefined) decision.value = choice;
                    configure(dialog);
                    dialog.showModal();
                    (decision && !decision.value ? decision : form.querySelector('textarea')).focus();
                }

                document.addEventListener('click', event => {
                    const opener = event.target.closest('[data-review-open]');
                    if (opener) openReview(opener.closest('[data-registration-actions]').querySelector('dialog'), opener.dataset.reviewOpen);
                    event.target.closest('[data-review-close]')?.closest('dialog')?.close();
                });
                document.addEventListener('change', event => {
                    if (event.target.matches('.registration-review-dialog select[name="decision"]')) configure(event.target.closest('dialog'));
                });
                const retry = document.querySelector('dialog[data-review-retry]');
                if (retry) openReview(retry);
            })();
        </script>
    @endpush
@endonce
