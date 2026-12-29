<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
class EnsureLoggedInAndDBRoleSelected extends EnsureLoggedInFromIMS
{
    public function handle(Request $request, Closure $next, $role = null)
    {
        return parent::handle($request, function (Request $request) use ($next, $role) {
            $user = $request->attributes->get('ims_user');
            $id = $user['current_db_role_id'] ?? null;
            $assignment = collect($user['db_roles'] ?? [])->firstWhere('assignment_id', $id);
            $scope = (int) ($assignment['scope_entity_id'] ?? 0);
            if (!$id || !$assignment || !$role || ($assignment['module'] ?? null) !== $role
                || $scope < 1 || !($assignment['is_active'] ?? true)) {
                return response()->json(['message' => 'Active scoped role required.'], 403);
            }

            if ($request->is('api/entity/profile', 'api/editor/entity/settings*')) {
                if ($request->has('entity_id') && (string) $scope !== (string) $request->input('entity_id')) {
                    return response()->json(['message' => 'Entity scope mismatch.'], 403);
                }
                $request->merge(['entity_id' => $scope]);
            }
            if ($request->is('api/post-categories*') && !$request->isMethod('GET')
                && $scope !== (int) config('ims.university_id')) {
                return response()->json(['message' => 'University scope required.'], 403);
            }

            $request->attributes->set('current_role_scope', $scope);
            return $next($request);
        });
    }
}
