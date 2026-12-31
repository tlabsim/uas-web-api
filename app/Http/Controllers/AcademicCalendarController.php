<?php

namespace App\Http\Controllers;

use App\Models\EntityProgramProfile;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class AcademicCalendarController extends Controller
{
    public function __invoke(Request $request)
    {
        $request->validate([
            'entity_id' => 'required|integer|min:1', 'program' => 'sometimes|integer|min:1',
            'session' => 'sometimes|integer|min:1',
        ]);
        $id = $request->integer('entity_id');
        $ims = rtrim(config('ims.api_base_url'), '/');
        try {
            $response = Http::acceptJson()->connectTimeout(2)->timeout(5)->get("$ims/entities/$id/calendar-sessions");
            abort_if($response->notFound(), 404);
            $data = $response->throw()->json('data');
        } catch (HttpClientException) {
            abort(503, 'Program calendar unavailable.');
        }
        abort_unless(($data['entity_id'] ?? null) === $id && is_array($data['programs'] ?? null), 503);

        $hidden = EntityProgramProfile::where('entity_id', $id)->where('status', 'Published')
            ->where(fn ($q) => $q->whereNull('published_at')->orWhere('published_at','<=',now()))
            ->where('is_visible', false)->pluck('ims_program_id');
        $programs = collect($data['programs'])->whereNotIn('id', $hidden)->values();
        $program = $request->has('program')
            ? $programs->firstWhere('id', $request->integer('program'))
            : ($programs->first(fn ($p) => !empty($p['sessions'])) ?? $programs->first());
        abort_if($request->has('program') && !$program, 404);
        $sessions = collect($program['sessions'] ?? [])->where('program_id', $program['id'] ?? null);
        $today = now('Asia/Dhaka')->toDateString();
        $session = $request->has('session') ? $sessions->firstWhere('id', $request->integer('session'))
            : ($sessions->first(fn ($s) => $s['start_date'] <= $today && (!$s['end_date'] || $s['end_date'] >= $today)) ?? $sessions->first());
        abort_if($request->has('session') && (!$session || !$request->has('program')), 404);

        $terms = [];
        $unavailable = false;
        if ($session) {
            $ams = rtrim((string) config('ims.ams_public_url'), '/');
            try {
                $result = $ams ? Http::acceptJson()->connectTimeout(2)->timeout(4)
                    ->get($ams.'/sessions/'.$session['id'].'/calendar')->throw()->json('data') : null;
                if (($result['session_id'] ?? null) !== $session['id'] || !is_array($result['terms'] ?? null)) {
                    $unavailable = true;
                } else {
                    foreach ($result['terms'] as $term) {
                        if ($term['number'] < 1 || $term['number'] > $session['number_of_terms']) continue;
                        $public = array_intersect_key($term, array_flip(['id','name','number','start','end','class_start','class_end','published_at']));
                        $public['events'] = array_map(fn ($event) => array_intersect_key($event, array_flip(['id','title','start','end'])), $term['events']);
                        $terms[] = $public;
                    }
                }
            } catch (HttpClientException) {
                $unavailable = true;
            }
        }

        return response()->json(['data' => compact('programs','program','session','terms','unavailable')])
            ->header('Cache-Control','no-store');
    }
}
