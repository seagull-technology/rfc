@php
    $letter = $letter ?? null;
    $attachmentOptions = __('app.official_letters.attachment_options');
    $isResubmission = old('letter_form') === ($letter ? (string) $letter->getKey() : 'create');
    $selectedAttachments = collect($isResubmission ? old('attachments', []) : $letter?->attachments)->filter()->values()->all();
    $letterDate = $letter?->letter_date?->format('Y-m-d') ?? now()->toDateString();
    $routedApprovals = collect($officialLetterApprovals ?? []);
    $securityRecipient = $letter
        ? ! $letter->isApplicantLetter() && $letter->targetEntity?->code === \App\Support\LocationSupportRequirements::PUBLIC_SECURITY_ENTITY_CODE
        : $routedApprovals->count() === 1 && data_get($routedApprovals->first(), 'target_entity_code') === \App\Support\LocationSupportRequirements::PUBLIC_SECURITY_ENTITY_CODE;
    $template = $securityRecipient ? \App\Support\PublicSecurityLetter::draft($application) : [];
    $fieldValue = static function (string $field, ?string $fallback = null) use ($letter, $template, $isResubmission) {
        $value = $letter ? $letter->{$field} : ($template[$field] ?? $fallback);

        return $isResubmission ? old($field, $value) : $value;
    };
    $status = $letter?->status ?? 'draft';
    $statusClass = $status === 'issued' ? 'success' : 'secondary';
    $displayApprovals = $letter
        ? ($letter->isApplicantLetter()
            ? collect([['target_entity_name' => $letter->recipientDisplayName()]])
            : ($letter->targetEntity ? collect([['target_entity_name' => $letter->targetEntity->displayName()]]) : ($letter->authorityApproval ? collect([$letter->authorityApproval]) : collect())))
        : $routedApprovals;
    $targetLabel = static function ($target): string {
        if (is_array($target)) {
            return $target['target_entity_name'] ?? $target['approval_label'] ?? __('app.dashboard.not_available');
        }

        return $target->entity?->displayName() ?? $target->localizedAuthority();
    };
@endphp

@csrf
<input type="hidden" name="letter_form" value="{{ $letter?->getKey() ?? 'create' }}">
@isset($method)
    @method($method)
@endisset

<div class="letter-container px-3">
    <div class="header-logo text-center mb-4">
        <img src="{{ asset('images/logo.svg') }}" alt="{{ config('app.name') }}" style="max-height: 110px;">
    </div>

    <div class="row g-3">
        @if ($securityRecipient && $letter)
            <div class="col-12">
                <button type="button" class="btn btn-outline-primary"
                        data-security-letter="{{ json_encode($template, JSON_UNESCAPED_UNICODE) }}"
                        data-replace-confirm="{{ __('app.official_letters.replace_security_letter') }}">
                    {{ __('app.official_letters.fill_security_letter') }}
                </button>
            </div>
            @once
                @push('scripts')
                    <script nonce="{{ $cspNonce ?? '' }}">
                        document.addEventListener('click', event => {
                            const button = event.target.closest('[data-security-letter]');
                            if (!button || !window.confirm(button.dataset.replaceConfirm)) return;
                            const fields = button.form.elements;
                            Object.entries(JSON.parse(button.dataset.securityLetter)).forEach(([name, value]) => {
                                fields.namedItem(name).value = value;
                            });
                            fields.namedItem('body').focus();
                        });
                    </script>
                @endpush
            @endonce
        @endif
        <div class="col-lg-4">
            <label class="form-label" for="{{ $formId }}_letter_date">{{ __('app.official_letters.letter_date') }}</label>
            <input id="{{ $formId }}_letter_date" name="letter_date" type="date" class="form-control" value="{{ $isResubmission ? old('letter_date', $letterDate) : $letterDate }}">
        </div>
        <div class="col-lg-4">
            <label class="form-label">{{ __('app.official_letters.serial_number') }}</label>
            <div class="form-control bg-light">{{ $letter?->serial_number ?: __('app.official_letters.auto_generated_serial') }}</div>
        </div>
        <div class="col-lg-4">
            <label class="form-label">{{ __('app.official_letters.status') }}</label>
            <div class="form-control bg-light d-flex align-items-center">
                <span class="badge bg-{{ $statusClass }}">{{ __('app.official_letters.statuses.'.$status) }}</span>
            </div>
        </div>
        <div class="col-lg-4">
            <label class="form-label" for="{{ $formId }}_recipient_prefix">{{ __('app.official_letters.recipient_prefix') }}</label>
            <input id="{{ $formId }}_recipient_prefix" name="recipient_prefix" type="text" class="form-control" value="{{ $fieldValue('recipient_prefix', app()->getLocale() === 'ar' ? 'عطوفة' : 'H.E.') }}">
        </div>
        <div class="col-lg-4">
            <label class="form-label" for="{{ $formId }}_recipient_name">{{ __('app.official_letters.recipient_name') }}</label>
            <input id="{{ $formId }}_recipient_name" name="recipient_name" type="text" class="form-control" value="{{ $fieldValue('recipient_name') }}" required>
        </div>
        <div class="col-12">
            <label class="form-label">{{ __('app.official_letters.automatic_recipients') }}</label>
            <div class="border rounded p-3 bg-light">
                @if ($letter?->targetEntity || $letter?->isApplicantLetter())
                    <span class="badge bg-primary-subtle text-primary">{{ $letter->recipientDisplayName() }}</span>
                @elseif ($displayApprovals->isNotEmpty())
                    <div class="d-flex gap-2 flex-wrap">
                        @foreach ($displayApprovals as $target)
                            <span class="badge bg-primary-subtle text-primary">{{ $targetLabel($target) }}</span>
                        @endforeach
                    </div>
                @else
                    <span class="text-muted">{{ __('app.official_letters.no_routed_authorities') }}</span>
                @endif
            </div>
        </div>
        <div class="col-12">
            <label class="form-label" for="{{ $formId }}_subject">{{ __('app.official_letters.subject') }}</label>
            <input id="{{ $formId }}_subject" name="subject" type="text" class="form-control" dir="auto" value="{{ $fieldValue('subject') }}" required>
        </div>
        <div class="col-12">
            <label class="form-label" for="{{ $formId }}_body">{{ __('app.official_letters.body') }}</label>
            <textarea id="{{ $formId }}_body" name="body" rows="10" class="form-control" dir="auto" required>{{ $fieldValue('body') }}</textarea>
        </div>
        <div class="col-12">
            <h6 class="fw-bold mb-3">{{ __('app.official_letters.attachments') }}</h6>
            <div class="row g-2">
                @foreach ($attachmentOptions as $key => $label)
                    <div class="col-lg-6">
                        <label class="d-flex align-items-center gap-2 border rounded p-2 mb-0 bg-light">
                            <input type="checkbox" name="attachments[]" value="{{ $label }}" @checked(in_array($label, $selectedAttachments, true))>
                            <span>{{ $label }}</span>
                        </label>
                    </div>
                @endforeach
            </div>
        </div>
    </div>
</div>
