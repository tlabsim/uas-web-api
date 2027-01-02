<?php

namespace App\Http\Controllers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;

final class GovernanceController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $params = $request->validate(['body' => ['sometimes', 'string', 'max:100', 'regex:/^[a-z0-9-]+$/D']]);
        $base = rtrim((string) config('ims.api_base_url'), '/');
        $key = config('ims.api_key');
        abort_unless($base && $key, 503);
        try {
            $response = Http::acceptJson()->withoutRedirecting()->connectTimeout(2)->timeout(6)
                ->withHeaders(['X-API-KEY' => $key])->get($base.'/governance', $params);
        } catch (ConnectionException) {
            abort(503);
        }
        abort_if($response->notFound(), 404);
        $rows = $response->json('data');
        abort_unless($response->ok() && $response->json('entity_id') === config('ims.university_id')
            && is_array($rows) && array_is_list($rows), 503);
        $detail = isset($params['body']);
        abort_if($detail && (count($rows) !== 1 || ($rows[0]['slug'] ?? null) !== $params['body']), 503);

        $data = [];
        foreach ($rows as $row) {
            abort_unless(isset($row['slug'], $row['name'], $row['category'])
                && preg_match('/^[a-z0-9-]+$/D', $row['slug']), 503);
            $body = Arr::only($row, ['slug','name','category','count']);
            if ($detail) {
                abort_unless(is_array($row['members'] ?? null), 503);
                $body['members'] = array_map(function ($m) {
                    abort_unless(isset($m['name'], $m['role']['designation'], $m['role']['id']), 503);
                    return Arr::only($m, ['name','photo','affiliation','override']) + [
                        'role' => Arr::only($m['role'], ['id','designation','description']),
                        'group' => isset($m['group']['id'], $m['group']['name'])
                            ? Arr::only($m['group'], ['id','name','description']) : null,
                        'contacts' => collect($m['contacts'] ?? [])->filter(fn ($c) => match ($c['type'] ?? '') {
                            'phone' => preg_match('/^\+?[0-9][0-9 ()-]{3,20}$/D', $c['value'] ?? ''),
                            'email' => filter_var($c['value'] ?? '', FILTER_VALIDATE_EMAIL),
                            default => false,
                        })->map(fn ($c) => Arr::only($c, ['type','value']))->values(),
                    ];
                }, $row['members']);
            }
            $data[] = $body;
        }
        return response()->json(compact('data'))->header('Cache-Control', 'no-store');
    }
}
