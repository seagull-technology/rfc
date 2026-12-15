<div class="col-12">
    <details class="border rounded p-3" @if (!empty($selectedScopes)) open @endif>
        <summary class="fw-semibold">{{ __('rfc_routing.site_info') }}</summary>
        <p class="form-text my-2">{{ __('rfc_routing.site_help') }}</p>
        <div class="row g-2">
            @foreach (\App\Support\RfcRouting::SITES as $site => $area)
                @php($visible = ! $area || $area === $governorateCode)
                <div class="col-md-6" data-site-area="{{ $area }}" @if (! $visible) hidden @endif>
                    <label class="d-flex gap-2 align-items-start">
                        <input class="form-check-input flex-shrink-0" type="checkbox"
                            name="filming_locations[{{ $scopeIndex }}][site_scopes][]" value="{{ $site }}"
                            @checked($visible && in_array($site, (array) $selectedScopes, true)) @disabled(! $visible)>
                        <span>{{ __('rfc_routing.sites.'.$site) }}</span>
                    </label>
                </div>
            @endforeach
        </div>
    </details>
</div>
