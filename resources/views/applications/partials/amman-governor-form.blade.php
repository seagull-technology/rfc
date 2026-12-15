@php
    $labels = __('app.applications.amman_governor');
    $gov = (array) old('amman_governor', data_get($annex, 'amman_governor', []));
    $organizer = $entity->registration_type === 'student'
        ? data_get($entity->metadata, 'university_name')
        : $entity->displayName();
    $defaults = [
        'event_type' => $labels['filming'],
        'subject' => old('project_name', $application->project_name),
        'organizer' => $organizer,
        'organizer_number' => $entity->registration_no,
        'national_id' => $user->national_id,
        'phone' => data_get($application->metadata, 'producer.contact_mobile') ?: $entity->phone ?: $user->phone,
    ];
@endphp
<div class="offcanvas offcanvas-end application-annex-offcanvas" tabindex="-1" id="AmmanGovernor" aria-labelledby="ammanGovernorTitle">
    <div class="offcanvas-header">
        <h2 id="ammanGovernorTitle" class="episode-playlist-title wp-heading-inline mb-0">
            <span class="position-relative">{{ __('app.applications.annex_sections.amman_governor') }}</span>
        </h2>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="{{ __('app.close') }}"></button>
    </div>
    <div class="offcanvas-body">
        <div class="section-form" data-amman-fields>
            <p class="alert alert-info">{{ $labels['hint'] }}</p>
            <div class="row g-3">
                @foreach (['event_type', 'subject', 'organizer', 'organizer_number'] as $key)
                    <div class="col-md-6">
                        <label class="form-label" for="gov_{{ $key }}">{{ $labels[$key] }}
                            @if ($key === 'organizer_number') ({{ $labels['optional'] }}) @endif
                        </label>
                        <input class="form-control" id="gov_{{ $key }}" name="amman_governor[{{ $key }}]"
                               value="{{ $gov[$key] ?? $defaults[$key] }}" @required($key !== 'organizer_number')
                               maxlength="{{ ['organizer_number' => 30, 'event_type' => 150][$key] ?? 255 }}">
                    </div>
                @endforeach
                <div class="col-md-6">
                    <label class="form-label" for="gov_role">{{ $labels['role'] }}</label>
                    <select id="gov_role" class="form-select" name="amman_governor[role]" required>
                        <option value="organizer">{{ $labels['host'] }}</option>
                        <option value="sponsor" @selected(($gov['role'] ?? '') === 'sponsor')>{{ $labels['sponsor'] }}</option>
                    </select>
                </div>
            </div>
            <h5 class="mt-4 mb-3">{{ $labels['venues'] }}</h5>
            <div data-amman-venues></div>
            <template data-amman-venue-template>
                <div class="border rounded p-3 mb-3" data-amman-venue>
                    <h6 class="text-break mb-1" data-venue-name></h6>
                    <p class="small text-muted" data-venue-dates dir="ltr"></p>
                    <div class="row g-3">
                        @foreach (['venue_number', 'amman_start', 'amman_end'] as $field)
                            <div class="col-md-4">
                                <label class="form-label w-100">{{ $labels[$field] }}
                                    @if ($field === 'venue_number') ({{ $labels['optional'] }}) @endif
                                    <input class="form-control mt-2" data-venue-field="{{ $field }}"
                                           @if ($field === 'venue_number') type="text" maxlength="30" @else type="time" required @endif>
                                </label>
                            </div>
                        @endforeach
                    </div>
                </div>
            </template>
            <div class="row g-3 mt-1">
                <div class="col-md-6">
                    <label class="form-label" for="gov_applicant">{{ $labels['applicant_name'] }}</label>
                    <input id="gov_applicant" class="form-control" value="{{ $user->displayName() }}" readonly>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="gov_national_id">{{ $labels['national_id'] }}</label>
                    <input class="form-control" id="gov_national_id" name="amman_governor[national_id]" dir="ltr"
                           value="{{ $gov['national_id'] ?? $defaults['national_id'] }}" inputmode="numeric" pattern="[0-9]{10}" maxlength="10" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="gov_phone">{{ $labels['phone'] }}</label>
                    <input type="tel" class="form-control" id="gov_phone" name="amman_governor[phone]" dir="ltr"
                           value="{{ $gov['phone'] ?? $defaults['phone'] }}" pattern="\+?[0-9](?:[ \-]?[0-9]){6,14}" maxlength="21" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="gov_previous">{{ $labels['previous'] }}</label>
                    <select id="gov_previous" name="amman_governor[previous]" class="form-select" required>
                        <option value="">{{ __('app.admin.select_placeholder') }}</option>
                        @foreach (['yes', 'no'] as $answer)
                            <option value="{{ $answer }}" @selected(($gov['previous'] ?? '') === $answer)>{{ $labels[$answer] }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-6" data-last-event hidden>
                    <label class="form-label" for="gov_last_date">{{ $labels['last_date'] }}</label>
                    <input type="date" class="form-control" id="gov_last_date" name="amman_governor[last_date]"
                           max="{{ now()->toDateString() }}" value="{{ $gov['last_date'] ?? '' }}" disabled>
                </div>
            </div>
            @include('applications.partials.amman-governor-checklist')
            <label class="form-check">
                <input type="checkbox" class="form-check-input" name="amman_governor[confirmed]" value="1" required
                       @checked(old('amman_governor.confirmed') || (!session()->hasOldInput() && ($gov['signed_by'] ?? null) === $user->getKey()))>
                <span class="form-check-label">{{ $labels['confirmed'] }}</span>
            </label>
        </div>
    </div>
    <div class="offcanvas-footer border-top">
        <div class="d-flex gap-3 p-3 justify-content-end">
            <button {!! $annexSaveButtonAttributes !!} class="btn btn-danger">{{ __('app.save') }}</button>
            <button type="button" class="btn btn-outline-primary" data-bs-dismiss="offcanvas">{{ __('app.close') }}</button>
        </div>
    </div>
</div>

@push('scripts')
    <script nonce="{{ $cspNonce ?? '' }}">
        (() => {
            const drawer = document.getElementById('AmmanGovernor');
            const form = drawer.closest('form');
            const table = form.querySelector('#filmingLocationsRequestTable tbody');
            const fields = drawer.querySelector('[data-amman-fields]');
            const venues = drawer.querySelector('[data-amman-venues]');
            const previous = drawer.querySelector('#gov_previous');
            const lastDate = drawer.querySelector('#gov_last_date');
            const subject = drawer.querySelector('#gov_subject');
            const project = form.querySelector('[name="project_name"]');
            const panels = new WeakMap();
            let mirrorSubject = project && (!subject.value || subject.value === project.value);

            function sync() {
                const cards = [...table.querySelectorAll('[data-filming-location-card]')]
                    .filter(card => card.querySelector('[data-location-governorate]').value === 'amman');
                form.querySelector('[data-amman-row]').hidden = !cards.length;
                if (mirrorSubject) subject.value = project.value;

                const active = cards.map(card => {
                    let panel = panels.get(card);
                    if (!panel) {
                        panel = drawer.querySelector('[data-amman-venue-template]').content.firstElementChild.cloneNode(true);
                        const initial = JSON.parse(card.dataset.ammanValues || '{}');
                        panel.querySelectorAll('[data-venue-field]').forEach(input => {
                            const key = input.dataset.venueField;
                            input.name = card.querySelector('[data-location-name]').name.replace('[location_name]', '[' + key + ']');
                            input.value = initial[key] || '';
                        });
                        panels.set(card, panel);
                    }
                    panel.querySelector('[data-venue-name]').textContent = card.querySelector('[data-location-name]').value;
                    const start = card.querySelector('[data-location-start-date]').value;
                    const end = card.querySelector('[data-location-end-date]').value;
                    panel.querySelector('[data-venue-dates]').textContent = [start, end].filter(Boolean).join(' – ');
                    const from = panel.querySelector('[data-venue-field="amman_start"]').value;
                    const to = panel.querySelector('[data-venue-field="amman_end"]');
                    to.setCustomValidity(start && start === end && from && to.value && to.value <= from
                        ? @js($labels['time_error']) : '');
                    return panel;
                });
                if (active.length !== venues.children.length || active.some((node, i) => venues.children[i] !== node)) {
                    venues.replaceChildren(...active);
                }
                fields.querySelectorAll('input, select').forEach(input => {
                    input.disabled = !cards.length;
                });
                lastDate.required = previous.value === 'yes';
                lastDate.disabled = !cards.length || !lastDate.required;
                lastDate.closest('[data-last-event]').hidden = lastDate.disabled;
                window.updateApplicationRequirementStatuses?.();
            }

            subject.addEventListener('input', () => { mirrorSubject = false; });
            ['input', 'change'].forEach(type => form.addEventListener(type, event => {
                if (table.contains(event.target) || drawer.contains(event.target) || event.target === project) sync();
            }));
            // Annex updates submit the entire form from the currently open drawer.
            form.addEventListener('click', event => {
                const save = event.target.closest('[data-annex-save][type="submit"]');
                if (!save || drawer.contains(save) || form.querySelector('[data-amman-row]').hidden) return;
                const invalid = fields.querySelector('input:invalid, select:invalid');
                if (!invalid || !window.bootstrap?.Offcanvas) return;
                event.preventDefault();
                const current = save.closest('.offcanvas');
                current.addEventListener('hidden.bs.offcanvas', () => {
                    drawer.addEventListener('shown.bs.offcanvas', () => invalid.reportValidity(), {once: true});
                    bootstrap.Offcanvas.getOrCreateInstance(drawer).show();
                }, {once: true});
                bootstrap.Offcanvas.getOrCreateInstance(current).hide();
            });
            new MutationObserver(sync).observe(table, { childList: true });
            drawer.addEventListener('show.bs.offcanvas', sync);
            sync();
        })();
    </script>
@endpush
