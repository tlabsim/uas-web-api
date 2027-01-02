<?php

namespace App\Http\Controllers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;

class PersonnelDirectoryController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $entityId = (int) $request->validate(['entity_id' => 'required|integer|min:1'])['entity_id'];
        $base = rtrim((string) config('ims.api_base_url'), '/');
        $key = config('ims.api_key');
        $unavailable = response()->json(['message' => 'Directory temporarily unavailable.'], 503);
        if (!$key || !$base) {
            return $unavailable;
        }

        $query = ['entity_id' => $entityId];
        if ($request->query('order') === 'diary') $query['order'] = 'diary';
        try {
            $response = Http::acceptJson()->withoutRedirecting()->timeout(6)
                ->withHeaders(['X-API-KEY' => $key])
                ->get($base.'/personnels/directory', $query);
        } catch (ConnectionException) {
            return $unavailable;
        }
        if ($response->notFound()) {
            return response()->json(['message' => 'Directory not found.'], 404);
        }
        $people = $response->json('data');
        if (!$response->ok() || $response->json('meta.entity_id') !== $entityId || !is_array($people) || !array_is_list($people)) {
            return $unavailable;
        }

        // Only forward the directory contract, never a generic personnel payload.
        $entries = collect($people)->map(fn ($person) => [
            ...Arr::only($person, ['name', 'designation', 'photo_url']),
            ...(isset($query['order']) && ($person['support_staff'] ?? false) === true ? ['support_staff' => true] : []),
            ...(isset($query['order']) && is_string($person['teacher_id'] ?? null)
                && preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $person['teacher_id'])
                ? ['teacher_id' => $person['teacher_id']] : []),
            ...(isset($query['order']) && in_array($person['personnel_type'] ?? null, ['Officer', 'Staff'], true)
                ? ['personnel_type' => $person['personnel_type']] : []),
            ...(isset($query['order']) && in_array($person['status'] ?? null, ['Active', 'On Leave', 'On Study Leave'], true)
                ? ['status' => $person['status']] : []),
            'roles' => collect($person['roles'])->map(fn ($role) => Arr::only($role, ['title', 'label', 'order'])),
            'contacts' => collect($person['contacts'])->map(fn ($contact) => [
                ...Arr::only($contact, ['type', 'value']),
                ...(isset($query['order']) && ($contact['primary'] ?? false) === true ? ['primary' => true] : []),
            ]),
        ]);

        $meta = ['entity_id' => $entityId, 'total' => $entries->count()];
        if (isset($query['order']) && $response->json('meta.order') === 'diary') $meta['order'] = 'diary';
        return response()->json(['status' => 'success', 'data' => $entries, 'meta' => $meta])
            ->header('Cache-Control', 'no-store');
    }
}
