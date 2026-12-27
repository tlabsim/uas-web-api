<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\Client\ConnectionException;

class EnsureLoggedInFromIMS
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->is('api/self/*')) {
            $identity = app(\Uas\Sso\Client::class)->identity($request);
            abort_unless($identity, 401);
            abort_unless(in_array('profile.edit', $identity['scopes'], true) && !empty($identity['personnel_id']), 403);
            $request->attributes->set('ims_user', $identity);
            return $next($request);
        }
        $token = $request->bearerToken();
        if (!is_string($token) || trim($token) === '') {
            return response()->json(['message' => 'Authentication required.'], 401);
        }

        $assignment = $request->header('X-IMS-Assignment');
        if ($this instanceof EnsureLoggedInAndDBRoleSelected && $assignment === null) {
            return response()->json(['message' => 'Select a dashboard assignment.'], 403);
        }
        $issuer = config('ims.sso_issuer');
        if ($assignment !== null && (!ctype_digit($assignment) || !config('ims.dashboard_client')
            || !str_starts_with((string) $issuer, 'https://') || !$request->bearerToken())) {
            return response()->json(['message' => 'Invalid dashboard assignment.'], 403);
        }
        try {
            $response = Http::acceptJson()->withToken($token)->withoutRedirecting()
                ->timeout(10)->get($assignment !== null ? rtrim($issuer, '/').'/api/sso/userinfo' : config('ims.auth_check_url'));
        } catch (ConnectionException) {
            return response()->json(['message' => 'IMS unavailable.'], 503);
        }

        if ($response->serverError() || $response->status() === 429) {
            return response()->json(['message' => 'IMS unavailable.'], 503);
        }

        if ($assignment !== null) {
            if ($response->status() === 401) {
                return response()->json(['message' => 'Invalid session.'], 401);
            }
            $claims = $response->json();
            if (!$response->ok() || !($this instanceof EnsureLoggedInAndDBRoleSelected)
                || ($claims['client_id'] ?? null) !== config('ims.dashboard_client')
                || empty($claims['sub']) || !is_string($claims['name'] ?? null)
                || !is_array($claims['db_roles'] ?? null) || !is_array($claims['scopes'] ?? null)
                || array_diff(['roles.read', 'roles.act'], $claims['scopes'])
                || !collect($claims['db_roles'] ?? [])->firstWhere('assignment_id', (int) $assignment)) {
                return response()->json(['message' => 'Dashboard access denied.'], 403);
            }
            $request->attributes->set('ims_user', [
                'id' => $claims['sub'], 'display_name' => $claims['name'], 'is_active' => true,
                'current_db_role_id' => (int) $assignment, 'db_roles' => $claims['db_roles'],
            ]);
            return $next($request);
        }
        $user = $response->json('user');
        if (!$response->successful() || $response->json('authenticated') !== true || empty($user['id'])) {
            return response()->json(['message' => 'Invalid session.'], 401);
        }
        if (empty($user['is_active'])) {
            return response()->json(['message' => 'Account inactive.'], 403);
        }

        $request->attributes->set('ims_user', $user);
        return $next($request);
    }
}
