<?php

namespace App\Http\Controllers;

use App\Models\EntityProfile;
use App\Models\EntityProgramProfile;
use App\Models\EntityStaticPage;
use App\Models\PersonnelAffiliationCache;
use App\Models\Post;
use App\Support\DiscoveryQuery;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class DiscoveryController extends Controller
{
    private function plain($value): string
    {
        $text = preg_replace('~<(script|style)\b[^>]*>.*?</\1>~is', ' ', (string) $value);

        return Str::squish(html_entity_decode(strip_tags(str_replace('<', ' <', $text)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    public function __invoke(Request $request)
    {
        $input = $request->validate([
            'entity_id' => 'sometimes|integer|min:1|exists:entity_profiles,entity_id',
            'q' => 'required|string|max:120', 'kind' => 'nullable|string|max:32',
            'page' => 'nullable|integer|min:1|max:10000', 'sort' => 'nullable|in:recent,relevance',
        ]);
        $scope = $request->integer('entity_id');
        $query = new DiscoveryQuery($input['q']);
        $phrase = $query->phrase;
        $terms = $query->terms;
        $hits = [];
        $partial = false;
        $sites = EntityProfile::with('cachedData')->when($scope, fn ($q) => $q->whereKey($scope))->get()->keyBy('entity_id');
        $addresses = $sites->map(fn ($site) => Str::lower($site->slug.' '.$site->cachedData?->short_name));
        $match = function ($kind, $id, $path, $title, $text = '', $aliases = '', $date = null, $photo = null) use (&$hits, $sites, $terms, $phrase, $query, $addresses) {
            $site = $sites->get($id);
            if (! $site || ! $terms || ! filled($site->slug)) {
                return;
            }
            $title = $this->plain($title);
            $text = $this->plain($text);
            $name = Str::lower($title);
            $other = Str::lower($this->plain("$aliases $kind"));
            $address = explode(' ', $addresses->get($id));
            if (in_array($kind, ['People', 'Programs', 'Websites', 'Directories'])) {
                $other .= ' '.Str::lower($site->cachedData?->full_name ?? '');
                $query->learn($site->slug.' '.$title);
            }
            $body = Str::lower($text);
            $score = $name === $phrase ? 200 : (str_starts_with($name, $phrase) ? 100 : (str_contains($name, $phrase) ? 65 : 0));
            if ($kind === 'Websites' && count($terms) === 1 && in_array(Str::lower($site->slug), reset($terms), true)) {
                $score += 250;
            }
            $pos = null;
            foreach ($terms as $word => $variants) {
                $weight = 0;
                foreach ($variants as $variant) {
                    // Don't turn every news item mentioning a teacher into a faculty result.
                    if ($variant !== (string) $word && ! in_array($kind, ['People', 'Directories']) && in_array('teacher', $variants, true)) {
                        continue;
                    }
                    $at = mb_strpos($body, $variant);
                    if ($at !== false) {
                        $pos ??= $at;
                    }
                    $points = str_contains($name, $variant) ? 32 : (str_contains($other, $variant) ? 14 : ($at !== false ? 3 : 0));
                    if (in_array($variant, $address, true)) {
                        $points = max($points, 9);
                    }
                    if ($points) {
                        $weight = max($weight, $points + ($variant === (string) $word ? 4 : 0));
                    }
                }
                if (! $weight) {
                    return;
                }
                $score += $weight;
            }
            if ($kind === 'Directories') {
                $score += 135;
            }
            if ($kind === 'Programs' && array_intersect(['bsc', 'msc', 'phd', 'degree', 'program', 'programs', 'undergraduate', 'masters'], array_keys($terms))) {
                $score += 65;
            }
            if ($kind === 'People' && array_intersect(['faculty', 'teachers', 'teacher', 'people', 'শিক্ষক'], array_keys($terms))) {
                $score += 35;
            }
            $start = max(0, ($pos ?? 0) - 65);
            if ($start < 35 || $kind === 'People') {
                $start = 0;
            } elseif (($space = mb_strpos($text, ' ', $start)) !== false && $space < $pos) {
                $start = $space + 1;
            }
            $hits[] = [
                'kind' => $kind, 'title' => $title, 'path' => $path, 'site' => $site->slug,
                'university' => $id == config('ims.university_id'),
                'source' => $site->cachedData?->short_name ?: $site->slug,
                'excerpt' => ($start ? '…' : '').Str::limit(mb_substr($text, $start), 185),
                'date' => $date?->toDateString(), 'photo' => $photo, 'score' => $score,
            ];
        };
        if ($terms && $sites->isNotEmpty()) {
            foreach ($sites as $id => $site) {
                $data = $site->cachedData;
                $match('Websites', $id, '', $data?->full_name ?: $site->slug, $site->entity_introduction,
                    implode(' ', [$site->slug, $data?->short_name, $data?->name_bn, $data?->entity_type]));
            }
            // Only offer a unit's indexes within that site or for an explicit unit query.
            foreach ($sites as $id => $site) {
                $main = $id == config('ims.university_id');
                $unit = Str::lower($site->slug ?? '');
                $name = Str::lower($site->cachedData?->full_name ?? '');
                $named = collect(array_keys($terms))->contains(fn ($word) => mb_strlen($word) >= 4 && str_contains($name, $word));
                if (! $main && ! $scope && ! isset($terms[$unit]) && ! $named) {
                    continue;
                }
                $specific = array_diff_key($terms, [$unit => true]);
                if (! $specific) {
                    continue;
                }
                $indexes = $main
                    ? ['University directory' => '/directory', 'Faculty directory' => '/faculty-directory', 'All updates' => '/updates', 'News' => '/updates/news',
                        'Notices' => '/updates/notice', 'Events' => '/updates/event', 'Research' => '/updates/research', 'Scholarships' => '/updates/scholarship']
                    : ['News' => '/news', 'Notices' => '/notices', 'Events' => '/events', 'Research' => '/research', 'Scholarships' => '/scholarships'];
                if (! $main && in_array(strtolower($site->cachedData?->entity_type ?? ''), ['department', 'institute'])) {
                    $indexes['Faculty directory'] = '/faculties';
                }
                foreach ($indexes as $label => $path) {
                    if (! collect($specific)->flatten()->contains(fn ($term) => str_contains(Str::lower($label), $term))) {
                        continue;
                    }
                    $match('Directories', $id, $path, $label);
                }
            }
            $published = fn ($q) => $q->whereNull('published_at')->orWhere('published_at', '<=', now());
            $pages = EntityStaticPage::where('page_status', 'Published')->where($published)
                ->when($scope, fn ($q) => $q->where('entity_id', $scope));
            $posts = Post::where('post_status', 'Published')->where($published)
                ->when($scope, fn ($q) => $q->where(fn ($q) => $q->where('owner_entity_id', $scope)
                    ->orWhereHas('taggedEntities', fn ($t) => $t->where('entity_id', $scope)->where('status', 'Approved'))));
            // Narrow candidates in SQL before ranking plain text. No wildcard input.
            foreach (array_slice($terms, 0, 6) as $variants) {
                $ids = $addresses->filter(fn ($address) => array_intersect($variants, explode(' ', $address)))->keys()->all();
                $this->narrow($pages, ['page_title', 'page_slug', 'page_excerpt', 'page_content'], $variants, 'pages', 'entity_id', $ids);
                $this->narrow($posts, ['post_title', 'post_excerpt', 'post_content', 'category', 'tags'], $variants,
                    'news notices events research posts', 'owner_entity_id', $ids, $scope);
            }
            foreach ($pages->lazyById(100) as $p) {
                $match('Pages', $p->entity_id, '/pages/'.rawurlencode($p->page_slug), $p->page_title,
                    $p->page_content ?: $p->page_excerpt, $p->page_slug.' '.$p->page_excerpt, $p->published_at);
            }
            foreach ($posts->with('postCategory:id,slug')->lazyById(100) as $p) {
                $category = strtolower($p->postCategory?->slug ?: $p->category);
                $kind = match ($category) {
                    'notice','noc','go' => 'Notices', 'event','activity' => 'Events', 'research' => 'Research',
                    'news','press-release' => 'News', default => 'Posts',
                };
                $match($kind, $scope ?: $p->owner_entity_id, '/posts/'.$p->id, $p->post_title,
                    $p->post_content ?: $p->post_excerpt, $category.' '.$p->tags.' '.$p->post_excerpt, $p->published_at);
            }
            $people = PersonnelAffiliationCache::where('is_active', true)
                ->when($scope, fn ($q) => $q->where('entity_id', $scope))
                ->join('personnels_cache as pc', 'pc.personnel_id', '=', 'personnel_affiliations_cache.personnel_id')
                ->leftJoin('personnel_profiles as pp', 'pc.personnel_id', '=', 'pp.personnel_id')
                ->where('pc.personnel_type', 'Teacher')->where('pc.status', 'Active')
                ->orderByDesc('is_primary')->orderBy('pc.seniority_order')
                ->get(['pc.personnel_id', 'entity_id', 'pc.title', 'pc.first_name', 'pc.last_name', 'pc.first_name_bn', 'pc.last_name_bn',
                    'pc.designation_name', 'pc.designation', 'pc.photo_url', 'pp.display_name', 'pp.short_bio', 'entity_name'])
                ->values();
            foreach ($people as $person) {
                $full = trim("$person->title $person->first_name $person->last_name");
                $designation = $person->designation_name ?: $person->designation;
                $match('People', $person->entity_id, '/faculty/'.rawurlencode($person->personnel_id), $person->display_name ?: $full,
                    "$designation · $person->entity_name".($person->short_bio ? " · $person->short_bio" : ''), "$full $person->first_name_bn $person->last_name_bn faculty teacher", null, $person->photo_url);
            }
            $profiles = EntityProgramProfile::whereIn('entity_id', $sites->keys())->get()
                ->keyBy(fn ($profile) => $profile->entity_id.':'.$profile->ims_program_id);
            foreach ($this->programs($sites->filter(fn ($s) => in_array(strtolower($s->cachedData?->entity_type ?? ''), ['department', 'institute']))->keys()->all(), $partial) as $program) {
                $id = $program['academic_unit_id'] ?? 0;
                $profile = $profiles->get($id.':'.$program['id']);
                if ($profile && ($profile->status !== 'Published' || ! $profile->is_visible || $profile->published_at?->isFuture())) {
                    continue;
                }
                $slug = $profile?->slug ?: ($program['program_code'] ?: $program['id']);
                $match('Programs', $id, '/programs/'.rawurlencode($slug), $profile?->display_title ?: $program['full_program_title'],
                    $profile?->summary ?: ($program['description'] ?? $program['short_program_title']),
                    implode(' ', [$slug, $program['short_program_title'], $program['full_program_title_bn'] ?? '', $profile?->overview]));
            }
        }
        // A teacher may have several affiliations. Keep the best matching public one.
        $unique = [];
        foreach ($hits as $hit) {
            $key = ($hit['kind'] === 'People' ? '' : $hit['site']).':'.$hit['path'];
            if (! isset($unique[$key]) || $unique[$key]['score'] < $hit['score']) {
                $unique[$key] = $hit;
            }
        }
        $hits = array_values($unique);
        $suggestion = $hits ? null : $query->correction();
        $counts = array_count_values(array_column($hits, 'kind'));
        ksort($counts);
        $kind = $input['kind'] ?? '';
        $all = count($hits);
        if ($kind) {
            $hits = array_values(array_filter($hits, fn ($row) => $row['kind'] === $kind));
        }
        $recent = ($input['sort'] ?? '') === 'recent';
        usort($hits, fn ($a, $b) => ($recent ? $b['date'] <=> $a['date'] : 0)
            ?: $b['score'] <=> $a['score'] ?: $b['date'] <=> $a['date'] ?: strcmp($a['title'], $b['title']) ?: strcmp($a['path'], $b['path']));
        $total = count($hits);
        $last = max(1, (int) ceil($total / 10));
        $page = min($last, (int) ($input['page'] ?? 1));

        return response()->json(['status' => 'success', 'data' => compact('suggestion', 'partial', 'counts', 'all', 'page', 'last', 'total') + [
            'items' => array_slice($hits, ($page - 1) * 10, 10),
        ]]);
    }

    private function narrow($builder, array $columns, array $variants, string $labels, string $owner, array $ids, int $scope = 0): void
    {
        // Approved cross-posts take the scoped site's address, just like their result links.
        if (($scope && in_array($scope, $ids)) || collect($variants)->contains(fn ($v) => str_contains($labels, $v))) {
            return;
        }
        $builder->where(function ($q) use ($columns, $variants, $ids, $owner) {
            if ($ids) {
                $q->whereIn($owner, $ids);
            }
            foreach ($variants as $variant) {
                foreach ($columns as $column) {
                    $q->orWhere($column, 'like', '%'.$variant.'%');
                }
            }
        });
    }

    private function programs(array $ids, bool &$partial): array
    {
        $base = rtrim(config('ims.api_base_url'), '/');
        $keys = array_map(fn ($id) => 'discover:academic:'.$id, $ids);
        $cached = Cache::many($keys);
        $missing = array_filter($ids, fn ($id) => ! isset($cached['discover:academic:'.$id]));
        // Don't wait for a failing IMS connection on every keystroke.
        $retry = Cache::many(array_map(fn ($id) => 'discover:retry:'.$id, $missing));
        $missing = array_filter($missing, fn ($id) => empty($retry['discover:retry:'.$id]));
        $deadline = microtime(true) + 4;
        foreach (array_chunk($missing, 8) as $batch) {
            if (microtime(true) >= $deadline) {
                break;
            }
            $responses = Http::pool(function ($pool) use ($base, $batch) {
                foreach ($batch as $id) {
                    $pool->as($id)->acceptJson()->connectTimeout(1)->timeout(3)
                        ->get("$base/entities/$id/programs", ['status' => 'Active', 'per_page' => 100]);
                }
            });
            foreach ($responses as $id => $response) {
                if (! $response instanceof Response || ! $response->successful() || ! is_array($response->json('data'))) {
                    Cache::put('discover:retry:'.$id, true, 15);

                    continue;
                }
                $key = 'discover:academic:'.$id;
                $cached[$key] = $response->json('data') ?? [];
                Cache::put($key, $cached[$key], 300);
                Cache::put($key.':last', $cached[$key], 1800);
            }
        }

        foreach ($keys as $key) {
            if (! isset($cached[$key])) {
                $partial = true;
                $cached[$key] = Cache::get($key.':last', []);
            }
        }

        return collect($cached)->filter()->collapse()->all();
    }
}
