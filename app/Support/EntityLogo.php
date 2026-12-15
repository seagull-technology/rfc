<?php

namespace App\Support;

use App\Models\Entity;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

class EntityLogo
{
    public static function canManage(?User $user, ?Entity $entity): bool
    {
        return $entity && ! $entity->trashed() && $entity->usesRegistrationWorkflow()
            && in_array($entity->group?->code, ['individuals', 'organizations'], true)
            && $user?->status === 'active'
            && $user->can('entities.view') && $user->can('entities.manage-logo')
            && in_array($user->primaryEntity()?->group?->code, ['admins', 'rfc'], true);
    }

    /**
     * @return array<int, string>
     */
    public static function validationRules(): array
    {
        return ['file', 'image', 'mimes:png', 'mimetypes:image/png', 'max:2048'];
    }

    /**
     * @return array<string, string>
     */
    public static function validationMessages(): array
    {
        return [
            'logo.image' => __('app.auth.logo_png_only'),
            'logo.mimes' => __('app.auth.logo_png_only'),
            'logo.mimetypes' => __('app.auth.logo_png_only'),
            'logo.max' => __('app.auth.logo_max_size'),
        ];
    }

    public static function version(Entity $entity): string
    {
        return substr(sha1(implode('|', [
            (string) data_get($entity->metadata, 'logo_path', ''),
            (string) data_get($entity->metadata, 'logo_size', ''),
            (string) data_get($entity->metadata, 'logo_mime', ''),
        ])), 0, 12);
    }

    public static function url(?Entity $entity, string $fallback = 'images/organization-placeholder.svg'): string
    {
        $path = data_get($entity?->metadata, 'logo_path');

        if (! $entity || ! is_string($path) || $path === '' || ! Storage::disk('local')->exists($path)) {
            return asset($fallback);
        }

        return route('entities.logo', ['entity' => $entity->getKey(), 'v' => self::version($entity)]);
    }

    public static function discardIfUnused(?string $path, string $registrationType): void
    {
        if (! $path || ! preg_match('~^registration-logos/'.preg_quote($registrationType, '~').'/[\w-]+\.[a-zA-Z0-9]+$~D', $path)) {
            return;
        }

        if (! Entity::withTrashed()->where('metadata->logo_path', $path)->exists()) {
            Storage::disk('local')->delete($path);
        }
    }
}
