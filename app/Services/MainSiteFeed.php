<?php

namespace App\Services;

use App\Models\EntityProfile;
use App\Models\EntityProgramProfile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use UnexpectedValueException;

class MainSiteFeed
{
    private function key(): string
    {
        return 'main-site:'.config('ims.university_id').':'.config('ims.api_base_url');
    }

    private function rows(string $path, array $query): iterable
    {
        $page = 1;
        do {
            $response = Http::acceptJson()->connectTimeout(2)->timeout(6)
                ->get(rtrim(config('ims.api_base_url'), '/').'/'.$path, $query + ['per_page' => 100, 'page' => $page])
                ->throw()->json();
            if (!is_array($response['data'] ?? null) || ($response['meta']['current_page'] ?? $page) != $page) {
                throw new UnexpectedValueException('Invalid IMS page');
            }
            yield from $response['data'];
        } while (++$page <= ($response['meta']['last_page'] ?? 1));
    }

    public function directory(): array
    {
        return Cache::remember($this->key().':units', 600, function () {
            $active = [];
            foreach ($this->rows('entities', ['is_active' => 1]) as $row) {
                if (!empty($row['is_active'])) {
                    $active[(int) $row['id']] = $row;
                }
            }
            $root = (int) config('ims.university_id');
            if (($active[$root]['type']['name'] ?? '') !== 'University') {
                throw new UnexpectedValueException('Missing university');
            }
            $profiles = EntityProfile::whereIn('entity_id', array_keys($active))->pluck('slug', 'entity_id');
            $units = [];
            $children = collect($active)->groupBy('parent_entity');
            $pending = [$root];
            while ($pending) {
                $id = array_pop($pending);
                if (isset($units[$id])) {
                    continue;
                }
                $row = $active[$id];
                $units[$id] = [
                    'id' => $id, 'parent' => $row['parent_entity'] ?? null, 'type' => $row['type']['name'],
                    'name' => $row['name'], 'name_bn' => $row['name_bn'] ?? null,
                    'code' => $row['short_name'] ?? null, 'slug' => $profiles[$id] ?? null,
                ];
                foreach ($children->get($id, []) as $child) {
                    $pending[] = $child['id'];
                }
            }

            return array_values($units);
        });
    }

    public function refreshPrograms(): int
    {
        $calendar = app(AmsCalendar::class);
        $catalog = [];
        foreach ($this->directory() as $unit) {
            if (!in_array($unit['type'], ['Department', 'Institute'], true)) {
                continue;
            }
            $id = $unit['id'];
            $byProgram = collect($calendar->programs($id))->keyBy('id');
            foreach ($this->rows("entities/$id/programs", ['status' => 'Active']) as $program) {
                if ($program['academic_unit_id'] == $id && $program['status'] === 'Active' && !empty($program['level']['name'])) {
                    $catalog[$id][] = [
                        'id' => (int) $program['id'],
                        'title' => $program['full_program_title'],
                        'level' => $program['level']['name'],
                        'years' => $program['duration_in_years'] ?? null,
                        'credits' => $program['credit_requirements'] ?? null,
                        'sessions' => collect($byProgram[$program['id']]['sessions'] ?? [])
                            ->where('program_id', $program['id'])
                            ->map(fn ($row) => [
                                'id' => (int) $row['id'], 'session' => $row['session'],
                                'batch_name' => $row['batch_name'] ?? null,
                            ])->values()->all(),
                    ];
                }
            }
        }
        // Publish only complete snapshots, never a half-refreshed catalogue.
        Cache::put($this->key().':catalog', $catalog, now()->addDay());

        return count($catalog);
    }

    public function data(): array
    {
        $catalog = Cache::get($this->key().':catalog', []);
        $units = $this->directory();
        $hidden = EntityProgramProfile::where('status', 'Published')->where('is_visible', false)
            ->where(fn ($q) => $q->whereNull('published_at')->orWhere('published_at', '<=', now()))
            ->get(['entity_id', 'ims_program_id'])->groupBy('entity_id');
        foreach ($units as $i => $unit) {
            $programs = collect($catalog[$unit['id']] ?? [])
                ->whereNotIn('id', $hidden->get($unit['id'], collect())->pluck('ims_program_id'))->values();
            $units[$i]['programs'] = $programs->all();
            $units[$i]['levels'] = $programs->pluck('level')->unique()->values()->all();
        }

        return ['university_id' => (int) config('ims.university_id'), 'units' => $units];
    }
}
