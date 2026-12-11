<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\OtpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class OtpController extends Controller
{
    private function shouldShowDebugCode(): bool
    {
        return app()->environment(['local', 'testing'])
            || (bool) config('services.otp_debug_fallback', false);
    }

    public function create(Request $request, OtpService $otpService): View|RedirectResponse
    {
        $user = $this->pendingUser($request);

        if (! $user) {
            return redirect()->route('login');
        }

        return view('auth.verify-otp', [
            'maskedPhone' => $this->maskPhone((string) $request->session()->get('pending_auth_phone')),
            'debugCode' => $this->shouldShowDebugCode()
                ? $request->session()->get('otp_debug_code')
                : null,
            'resendAvailableIn' => $otpService->resendAvailableIn($user),
        ]);
    }

    public function store(Request $request, OtpService $otpService): RedirectResponse|JsonResponse
    {
        $request->validate([
            'code' => ['required', 'digits:5'],
        ]);

        $user = $this->pendingUser($request);

        if (! $user) {
            return $request->expectsJson()
                ? response()->json(['redirect' => route('login')], 401)
                : redirect()->route('login');
        }

        if (! $otpService->verifyLoginOtp($user, $request->string('code')->toString())) {
            $message = __('app.auth.otp_invalid');

            return $request->expectsJson()
                ? response()->json(['errors' => ['code' => [$message]]], 422)
                : back()->withErrors(['code' => $message]);
        }

        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put('current_entity_id', $request->session()->pull('pending_auth_entity_id'));
        $request->session()->forget([
            'pending_auth_user_id',
            'pending_auth_identifier',
            'pending_auth_phone',
            'otp_debug_code',
        ]);

        $user->forceFill([
            'last_login_at' => now(),
        ])->save();

        return $request->expectsJson()
            ? response()->json(['verified' => true, 'redirect' => route('dashboard')])
            : redirect()->route('dashboard');
    }

    public function resend(Request $request, OtpService $otpService): RedirectResponse
    {
        $user = $this->pendingUser($request);

        if (! $user) {
            return redirect()->route('login');
        }

        $resendAvailableIn = $otpService->resendAvailableIn($user);

        if ($resendAvailableIn > 0) {
            return back()->withErrors([
                'resend' => __('app.auth.otp_resend_wait', [
                    'time' => $this->formatCountdown($resendAvailableIn),
                ]),
            ]);
        }

        $issuedOtp = $otpService->issueLoginOtp(
            user: $user,
            ipAddress: $request->ip(),
            userAgent: (string) $request->userAgent(),
        );

        if (! $issuedOtp['sms']['ok'] && ! config('services.otp_debug_fallback', false)) {
            return back()->withErrors([
                'code' => __('app.auth.otp_resend_failed'),
            ]);
        }

        $request->session()->put('pending_auth_phone', $issuedOtp['phone']);

        if ($this->shouldShowDebugCode()) {
            $request->session()->put('otp_debug_code', $issuedOtp['code']);
        }

        return back()->with('status', ! $issuedOtp['sms']['ok'] && $this->shouldShowDebugCode()
            ? __('app.auth.otp_debug_fallback_status')
            : __('app.auth.otp_resent'));
    }

    private function pendingUser(Request $request): ?User
    {
        $pendingUserId = $request->session()->get('pending_auth_user_id');

        if (! $pendingUserId) {
            return null;
        }

        return User::query()->find($pendingUserId);
    }

    private function maskPhone(string $phone): string
    {
        if ($phone === '') {
            return __('app.auth.registered_phone_fallback');
        }

        $length = strlen($phone);

        if ($length <= 4) {
            return str_repeat('*', $length);
        }

        return str_repeat('*', max($length - 4, 0)).substr($phone, -4);
    }

    private function formatCountdown(int $seconds): string
    {
        return sprintf('%02d:%02d', intdiv($seconds, 60), $seconds % 60);
    }
}
