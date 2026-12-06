<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response;

class RestrictRfcSupport
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($request->routeIs('logout')) {
            return $next($request);
        }

        abort_if($user->registration_type === 'staff' && ! $user->isOperationallyActive(), 403);

        // Check all teams before any dashboard, approval or entity-context action.
        // A forged header or stale session must never unlock another workspace.
        $assignments = DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('model_type', $user->getMorphClass())
            ->where('model_id', $user->id)
            ->get(['roles.name', 'model_has_roles.entity_id']);
        $support = $assignments->firstWhere('name', 'rfc_it_support');

        if (! $support) {
            return $next($request);
        }

        $entity = $user->primaryEntity();
        abort_unless($assignments->count() === 1
            && $user->isOperationallyActive()
            && $entity?->code === 'rfc-jordan'
            && $entity->group?->code === 'rfc'
            && $entity->isOperationallyActive()
            && (string) $entity->id === (string) $support->entity_id
            && (string) app(PermissionRegistrar::class)->getPermissionsTeamId() === (string) $entity->id
            && $user->can('rfc.users.manage'), 403);

        $request->attributes->set('rfc_support', true);
        if ($request->routeIs('dashboard')) {
            return redirect()->route('rfc.staff.index');
        }

        abort_unless($request->routeIs('rfc.staff.*', 'staff.profile.*', 'profile.show'), 403);

        return $next($request);
    }
}
