@extends('layouts.auth', ['title' => $pageTitle ?? __('app.auth.verify_title')])

@php
    $resendSeconds = max(0, (int) ($resendAvailableIn ?? 0));
    $resendCountdown = sprintf('%02d:%02d', intdiv($resendSeconds, 60), $resendSeconds % 60);
@endphp

@section('content')
    <div class="wrapper">
        <section class="sign-in-page auth-visual-page">
            <div class="container">
                <div class="justify-content-center align-items-center height-self-center row">
                    <div class="align-self-center col-lg-5 col-md-12">
                        <div class="sign-user_card auth-visual-card">
                            <a class="auth-brand-logo-badge" href="{{ route('home') }}">
                                <img class="img-fluid logo auth-brand-logo" src="{{ asset('images/rfc-logo-white.png') }}" alt="{{ config('app.name') }}">
                            </a>
                            <div class="sign-in-page-data">
                                <div class="sign-in-from w-100 m-auto">
                                    @include('auth.partials.alerts')

                                    <h3 class="mb-3 text-center">{{ $heading ?? __('app.auth.verify_heading') }}</h3>
                                    <form class="mt-4" method="POST" action="{{ $formAction ?? route('otp.store') }}" id="otp-form">
                                        @csrf
                                        <input type="hidden" id="otp-code">

                                        <div class="form-group mt-3 text-center">
                                            <div class="form-label mb-3" id="otp-intro">
                                                {{ $intro ?? __('app.auth.verify_intro') }}
                                                @isset($maskedPhone)
                                                    <bdi class="otp-phone" dir="ltr">{{ $maskedPhone }}</bdi>
                                                @endisset
                                            </div>
                                            <noscript>
                                                <input class="form-control text-center" name="code" required dir="ltr"
                                                    inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{5}" aria-labelledby="otp-intro">
                                            </noscript>
                                            <div id="otp-digits" dir="ltr" role="group" aria-labelledby="otp-intro" hidden>
                                                @for ($index = 0; $index < 5; $index++)
                                                    <input
                                                        type="text"
                                                        maxlength="5"
                                                        dir="ltr"
                                                        inputmode="numeric"
                                                        autocomplete="{{ $index === 0 ? 'one-time-code' : 'off' }}"
                                                        class="form-control text-center otp-input"
                                                        aria-label="{{ __('app.auth.otp_digit', ['digit' => $index + 1]) }}"
                                                        data-index="{{ $index }}"
                                                        @if ($index === 0) autofocus data-otp-autofocus="true" @endif
                                                    />
                                                @endfor
                                                <div class="otp-indicator" aria-hidden="true">
                                                    <svg viewBox="0 0 32 32" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round">
                                                        <path pathLength="1" d="M6 16l7 7L26 9"/>
                                                    </svg>
                                                </div>
                                            </div>
                                            <div id="otp-error" class="alert alert-danger mt-3" role="alert" hidden></div>
                                        </div>

                                        @if ($debugCode)
                                            <div class="alert alert-success mt-3">{{ __('app.auth.debug_code') }} <strong dir="ltr">{{ $debugCode }}</strong></div>
                                        @endif

                                        <button type="submit" class="btn btn-danger w-100 custom-sign-btn mt-4" aria-live="polite">
                                            {{ $submitLabel ?? __('app.auth.verify_submit') }}
                                        </button>
                                    </form>
                                </div>
                            </div>
                            <div class="mt-2">
                                @if ($showRegistrationLink ?? true)
                                    <div class="d-flex justify-content-center links">
                                        {{ __('app.auth.no_account_question') }}
                                        <a href="{{ route('register') }}" class="auth-secondary-link {{ app()->getLocale() === 'ar' ? 'me-2' : 'ms-2' }}">{{ __('app.auth.create_account') }}</a>
                                    </div>
                                @endif

                                <div class="d-flex flex-column align-items-center justify-content-center links">
                                    <form
                                        method="POST"
                                        action="{{ $resendAction ?? route('otp.resend') }}"
                                        id="otp-resend-form"
                                        data-resend-seconds="{{ $resendSeconds }}"
                                    >
                                        @csrf
                                        <button
                                            type="submit"
                                            class="btn btn-link f-link auth-secondary-link p-0"
                                            id="otp-resend-button"
                                            @disabled($resendSeconds > 0)
                                        >
                                            <span id="otp-resend-label">{{ __('app.auth.resend_code') }}</span>
                                        </button>
                                    </form>
                                    <div
                                        id="otp-resend-countdown"
                                        class="auth-resend-countdown"
                                        @if ($resendSeconds <= 0) hidden @endif
                                    >
                                        {{ __('app.auth.resend_available_in') }}
                                        <span id="otp-resend-time" dir="ltr">{{ $resendCountdown }}</span>
                                    </div>
                                    @error('resend')
                                        <div class="alert alert-danger py-2 mt-2 mb-0">{{ $message }}</div>
                                    @enderror
                                </div>

                                <div class="d-flex justify-content-center links mt-2">
                                    <a href="{{ route('login') }}" class="f-link auth-secondary-link">{{ __('app.auth.back_to_login') }}</a>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </div>
@endsection

@push('styles')
    <style nonce="{{ $cspNonce ?? '' }}">
        .otp-phone {
            display: inline-block;
            direction: ltr;
            unicode-bidi: isolate;
            white-space: nowrap;
            font: 600 1rem/1.5 ui-monospace, monospace;
            letter-spacing: .05em;
            margin-inline: .25rem;
        }
        #otp-digits:not([hidden]) {
            position: relative;
            direction: ltr;
            display: grid;
            grid-template-columns: repeat(5, minmax(0, 1fr));
            gap: clamp(.4rem, 2vw, .75rem);
            max-width: 22rem;
            margin: 0 auto;
            align-items: center;
        }
        #otp-digits .otp-input {
            min-width: 0;
            height: auto;
            aspect-ratio: 1;
            padding: 0;
            border-radius: .65rem;
            font: 600 clamp(1.35rem, 5vw, 1.75rem)/1 system-ui, sans-serif;
            font-variant-numeric: tabular-nums;
            color: white;
            background-color: rgba(7, 9, 11, .85);
        }
        #otp-digits .otp-input:focus {
            border-color: #ed9c91;
            box-shadow: 0 0 0 3px rgba(213, 100, 87, .25);
        }
        .otp-indicator {
            display: none;
            position: absolute;
            inset: 0;
            margin: auto;
            width: 2.8rem;
            height: 2.8rem;
            border-radius: 50%;
            pointer-events: none;
        }
        #otp-form[data-state] .otp-input { opacity: 0; }
        #otp-form[data-state] .otp-indicator { display: grid; place-items: center; }
        #otp-form[data-state="checking"] .otp-indicator {
            border: 3px solid rgba(255,255,255,.15);
            border-inline-color: #ffc2b6;
            animation: otp-emerge .24s .28s backwards, otp-spin .65s linear infinite;
        }
        .otp-indicator svg { display: none; }
        #otp-form[data-state="verified"] .otp-indicator {
            background: #51d9a1;
            color: #082c20;
            box-shadow: 0 0 0 .35rem rgba(81,217,161,.13);
            animation: otp-pop .3s ease-out;
        }
        #otp-form[data-state="verified"] svg {
            display: block;
            width: 72%;
            stroke-dasharray: 1;
            animation: otp-tick .32s ease-out;
        }
        #otp-form[data-state="verified"] button { background: #146346; border-color: #146346; opacity: 1; }
        @keyframes otp-emerge { from { opacity: 0; } }
        @keyframes otp-spin { to { transform: rotate(360deg); } }
        @keyframes otp-pop { from { transform: scale(.5); } 70% { transform: scale(1.12); } }
        @keyframes otp-tick { from { stroke-dashoffset: 1; } to { stroke-dashoffset: 0; } }
        @media (prefers-reduced-motion: reduce) {
            #otp-form .otp-indicator, #otp-form .otp-indicator svg { animation: none !important; }
        }
    </style>
@endpush

@push('scripts')
    <script nonce="{{ $cspNonce ?? '' }}">
        document.addEventListener('DOMContentLoaded', function () {
            const inputs = Array.from(document.querySelectorAll('.otp-input'));
            const hiddenCode = document.getElementById('otp-code');
            const form = document.getElementById('otp-form');

            const digits = document.getElementById('otp-digits');
            const submit = form.querySelector('button[type="submit"]');
            const submitLabel = submit.textContent.trim();
            const error = document.getElementById('otp-error');
            const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
            const resendForm = document.getElementById('otp-resend-form');
            const resendButton = document.getElementById('otp-resend-button');
            const resendLabel = document.getElementById('otp-resend-label');
            const countdown = document.getElementById('otp-resend-countdown');
            const countdownTime = document.getElementById('otp-resend-time');
            const availableAt = Date.now() + Number(resendForm.dataset.resendSeconds) * 1000;
            let timerId;

            const renderCountdown = function () {
                const seconds = Math.max(0, Math.ceil((availableAt - Date.now()) / 1000));
                const minutes = String(Math.floor(seconds / 60)).padStart(2, '0');
                const remainder = String(seconds % 60).padStart(2, '0');
                countdownTime.textContent = minutes + ':' + remainder;
                resendButton.disabled = seconds > 0 || !!form.dataset.state;
                countdown.hidden = seconds <= 0;
                if (seconds <= 0) window.clearInterval(timerId);
            };

            const focusDigit = function (input) {
                input.focus({ preventScroll: true });
                input.select();
            };

            const normalize = text => text.replace(/[٠-٩۰-۹]/g, digit => digit.charCodeAt(0) & 15)
                .replace(/[^0-9]/g, '');

            const fill = function (index, value) {
                if (form.dataset.state) return;
                error.hidden = true;
                const code = normalize(value);
                if (code.length === inputs.length) index = 0;
                if (!code || code.length > inputs.length - index) {
                    inputs[index].value = '';
                    return;
                }

                Array.from(code).forEach((digit, offset) => inputs[index + offset].value = digit);
                const empty = inputs.find(input => !input.value);
                if (empty) {
                    focusDigit(inputs[index + code.length] || empty);
                } else {
                    submit.click();
                }
            };

            inputs.forEach(function (input, index) {
                input.addEventListener('focus', () => input.select());
                input.addEventListener('click', () => input.select());
                input.addEventListener('input', event => {
                    if (event.isComposing) return;
                    const value = event.data?.length === 1 && input.value.length === 2 ? event.data : input.value;
                    fill(index, value);
                });
                input.addEventListener('paste', event => {
                    if (!event.clipboardData) return;
                    event.preventDefault();
                    fill(index, event.clipboardData.getData('text'));
                });
                input.addEventListener('keydown', event => {
                    if (form.dataset.state) return;
                    if (event.key === 'Backspace' && !input.value && index > 0) {
                        event.preventDefault();
                        inputs[index - 1].value = '';
                        focusDigit(inputs[index - 1]);
                    }
                    if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
                        event.preventDefault();
                        focusDigit(inputs[index + (event.key === 'ArrowLeft' ? -1 : 1)] || input);
                    }
                });
            });

            // Spiral each box from its actual position into the centre of the row.
            const gather = function () {
                if (reducedMotion.matches || !digits.animate) return Promise.resolve();
                const center = digits.clientWidth / 2;
                return Promise.all(inputs.map((input, index) => {
                    const start = input.offsetLeft + input.offsetWidth / 2 - center;
                    const frames = Array.from({ length: 25 }, (_, step) => {
                        const t = step / 24;
                        const angle = 2 * Math.PI * t;
                        const x = start * ((1 - t) * Math.cos(angle) - 1);
                        const y = (start * .32 || 18) * (1 - t) * Math.sin(angle);
                        return {
                            transform: 'translate(' + x + 'px,' + y + 'px) rotate(' + t * 270 + 'deg) scale(' + (1 - .9 * t) + ')',
                            opacity: Math.min(1, (1 - t) * 3),
                        };
                    });
                    return input.animate(frames, {
                        duration: 540, delay: index * 20, easing: 'ease-in-out', fill: 'backwards',
                    }).finished.catch(() => {});
                }));
            };

            form.addEventListener('submit', async function (event) {
                event.preventDefault();
                if (form.dataset.state || resendForm.dataset.rfcSubmitting) return;
                const empty = inputs.find(input => !input.value);
                if (empty) return focusDigit(empty);

                hiddenCode.value = inputs.map(input => input.value).join('');
                error.hidden = true;
                submit.disabled = true;
                submit.textContent = @json(__('app.auth.otp_checking'));
                inputs.forEach(input => input.readOnly = true);
                document.activeElement.blur();
                form.dataset.state = 'checking';
                renderCountdown();

                const animation = gather();
                const controller = new AbortController();
                const timeout = setTimeout(() => controller.abort(), 15000);
                let message = @json(__('app.auth.otp_check_failed'));
                try {
                    const response = await fetch(form.action, {
                        method: 'POST', body: new FormData(form), headers: { Accept: 'application/json' },
                        signal: controller.signal, redirect: 'error', mode: 'same-origin',
                    });
                    if (response.status === 419 || response.status === 401) {
                        window.location.reload();
                        return;
                    }
                    if (response.status === 429) message = @json(__('app.auth.otp_throttled'));
                    const result = await response.json();
                    await animation;
                    if (response.ok && result.verified === true && typeof result.redirect === 'string'
                        && new URL(result.redirect, location.href).origin === location.origin) {
                        form.dataset.state = 'verified';
                        submit.textContent = @json(__('app.auth.otp_verified'));
                        setTimeout(() => location.replace(result.redirect), reducedMotion.matches ? 300 : 750);
                        return;
                    }
                    if (response.status === 422) {
                        message = @json(__('app.auth.otp_invalid'));
                        inputs.forEach(input => input.value = '');
                    }
                } catch {
                    // A network error is not a verification result. Allow a manual retry.
                    await animation;
                } finally {
                    clearTimeout(timeout);
                    hiddenCode.value = '';
                }

                delete form.dataset.state;
                inputs.forEach(input => input.readOnly = false);
                submit.disabled = false;
                submit.textContent = submitLabel;
                renderCountdown();
                error.textContent = message;
                error.hidden = false;
                focusDigit(inputs[0]);
            });

            resendForm.addEventListener('submit', function (event) {
                if (resendButton.disabled) {
                    event.preventDefault();
                    return;
                }
                resendButton.disabled = true;
                resendLabel.textContent = @json(__('app.auth.resending_code'));
            });

            hiddenCode.name = 'code';
            digits.hidden = false;
            timerId = window.setInterval(renderCountdown, 1000);
            renderCountdown();
            focusDigit(inputs[0]);
        });
    </script>
@endpush
