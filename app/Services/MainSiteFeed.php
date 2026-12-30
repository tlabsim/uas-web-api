<?php

namespace App\Services;

use App\Models\EntityProfile;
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
        $levels = [];
        foreach ($this->directory() as $unit) {
            if (!in_array($unit['type'], ['Department', 'Institute'], true)) {
                continue;
            }
            $id = $unit['id'];
            foreach ($this->rows("entities/$id/programs", ['status' => 'Active']) as $program) {
                if ($program['academic_unit_id'] == $id && $program['status'] === 'Active' && !empty($program['level']['name'])) {
                    $levels[$id][] = $program['level']['name'];
                }
            }
        }
        // Publish only complete snapshots, never a half-refreshed catalogue.
        Cache::put($this->key().':levels', array_map(fn ($list) => array_values(array_unique($list)), $levels), now()->addDay());

        return count($levels);
    }

    public function data(): array
    {
        $levels = Cache::get($this->key().':levels', []);
        $units = $this->directory();
        foreach ($units as $i => $unit) {
            $units[$i]['levels'] = $levels[$unit['id']] ?? [];
        }

        return ['university_id' => (int) config('ims.university_id'), 'units' => $units];
    }
}
