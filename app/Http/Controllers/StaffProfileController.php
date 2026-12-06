<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\PasswordPolicy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StaffProfileController extends Controller
{
    private function member(Request $request): User
    {
        $user = $request->user();
        $entity = $user->primaryEntity();
        abort_unless($user->isOperationallyActive() && $entity?->isOperationallyActive()
            && in_array($entity->group?->code, ['admins', 'rfc'], true), 403);

        return $user;
    }

    public function show(Request $request): View
    {
        return view('staff.profile', ['user' => $this->member($request)]);
    }

    public function image(Request $request): StreamedResponse
    {
        $path = $this->member($request)->staffPhotoPath();
        $disk = Storage::disk('local');
        abort_unless($disk->exists($path), 404);

        return $disk->response($path, 'avatar.jpg', ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function update(Request $request): RedirectResponse
    {
        $user = $this->member($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'photo' => ['bail', 'nullable', 'file', 'max:2048', 'mimes:jpg,jpeg,png'],
            'remove_photo' => ['nullable', 'boolean'],
        ]);
        $disk = Storage::disk('local');
        if ($request->hasFile('photo')) {
            // IIS can supply a readable upload whose getRealPath() is false.
            // Check the same bounded bytes we decode, before allocating image pixels.
            $bytes = $request->file('photo')->get();
            $size = $bytes ? @getimagesizefromstring($bytes) : false;
            if (! $size || ! in_array($size[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)
                || min($size[0], $size[1]) < 1 || max($size[0], $size[1]) > 2048) {
                throw ValidationException::withMessages(['photo' => __('staff.photo_hint')]);
            }

            $source = @imagecreatefromstring($bytes);
            if (! $source) {
                throw ValidationException::withMessages(['photo' => __('staff.photo_hint')]);
            }
            // Save only newly encoded pixels, never uploaded bytes or metadata.
            $side = min(imagesx($source), imagesy($source));
            $thumb = imagecreatetruecolor(256, 256);
            imagefill($thumb, 0, 0, 0xFFFFFF);
            imagecopyresampled($thumb, $source, 0, 0, intdiv(imagesx($source) - $side, 2), intdiv(imagesy($source) - $side, 2), 256, 256, $side, $side);
            ob_start();
            imagejpeg($thumb, null, 90);
            $jpeg = ob_get_clean();
            abort_unless($jpeg && $disk->put($user->staffPhotoPath(), $jpeg), 500);
        } elseif ($request->boolean('remove_photo')) {
            abort_unless($disk->delete($user->staffPhotoPath()), 500);
        }
        $user->update(['name' => $data['name']]);

        return redirect()->route('staff.profile.show')->with('status', __('staff.saved'));
    }

    public function password(Request $request): RedirectResponse
    {
        $member = $this->member($request);
        $data = $request->validate([
            'current_password' => ['required', 'string', 'current_password:web'],
            'password' => ['required', 'string', 'different:current_password', 'confirmed', PasswordPolicy::rule()],
        ]);
        DB::transaction(function () use ($member, $data, $request) {
            $user = User::lockForUpdate()->findOrFail($member->id);
            abort_unless(Hash::check($data['current_password'], $user->password), 403);
            $user->forceFill(['password' => Hash::make($data['password']), 'password_changed_at' => now(),
                'must_change_password' => false, 'remember_token' => Str::random(60)])->save();
            Password::deleteToken($user);
            DB::table('login_otps')->where('user_id', $user->id)->whereNull('consumed_at')->update(['consumed_at' => now()]);
            DB::table('sessions')->where('user_id', $user->id)->where('id', '!=', $request->session()->getId())->delete();
        });
        $member->refresh();
        $request->session()->regenerate(true);

        return redirect()->route('staff.profile.show')->with('status', __('app.admin.users.password_updated'));
    }
}
