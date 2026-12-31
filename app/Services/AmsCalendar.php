<?php

namespace App\Services;

use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\Http;

final class AmsCalendar
{
    public function programs(int $unit): array
    {
        $base = rtrim((string) config('ims.ams_internal_url'), '/');
        $token = config('ims.ams_calendar_token');
        if (!$token && app()->environment('local') && is_file(storage_path('app/private/web-calendar.key'))) {
            $token = trim(file_get_contents(storage_path('app/private/web-calendar.key')));
        }
        abort_unless($base && $token, 503);
        try {
            $response = Http::acceptJson()->withoutRedirecting()->withToken($token)
                ->connectTimeout(2)->timeout(10)->get("$base/entities/$unit/academic-calendar");
            abort_if($response->notFound(), 404);
            $data = $response->throw()->json('data');
        } catch (HttpClientException) {
            abort(503, 'Program calendar unavailable.');
        }
        abort_unless(($data['entity_id'] ?? null) === $unit && is_array($data['programs'] ?? null), 503);
        return $data['programs'];
    }
}
