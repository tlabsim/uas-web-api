<?php

namespace App\Services;

use App\Models\EntityCache;
use App\Models\EntityProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class TemplateNavigation
{
    public const STATE = '_template_navigation';

    /** Initialize on either the site's or the curator's first visit. */
    public function ensure(int $entityId): ?array
    {
        $profile = EntityProfile::with('cachedData')->find($entityId);
        if (!$profile?->cachedData || blank($profile->slug)) {
            return null;
        }

        $settings = $profile->webSettings()
            ->whereIn('setting_key', [self::STATE, 'club_home', 'site_features', 'homepage_sections_disabled'])
            ->get();
        $appearance = $settings->filter(fn ($row) =>
            str_replace('_', ' ', strtolower($row->key_group ?? '')) === 'website appearance'
        )->pluck('value', 'setting_key')->all();
        $defaults = $this->links($profile, $appearance);
        $state = json_decode($settings->firstWhere('setting_key', self::STATE)?->value ?? '', true);
        if (($state['defaults'] ?? null) === $defaults) {
            return $state['entries'];
        }

        return DB::transaction(function () use ($entityId, $defaults) {
            // Serialize concurrent first visits, including when there are no categories yet.
            $profile = EntityProfile::lockForUpdate()->findOrFail($entityId);
            $marker = $profile->webSettings()->firstOrNew(['setting_key' => self::STATE]);
            $state = json_decode($marker->value ?? '', true);
            if (($state['defaults'] ?? null) === $defaults) {
                return $state['entries'];
            }

            $entries = $state['entries'] ?? [];
            $categories = $profile->pageCategories()->lockForUpdate()->get()->keyBy('id');
            $order = $categories->isEmpty() ? 0 : $categories->max('menu_order') + 1;
            foreach ($entries as $key => $entry) {
                $category = $categories->get($entry['id']);
                // A missing row is an intentional deletion. Never recreate it.
                if (!$category || $category->link_url !== $entry['url']) {
                    continue;
                }
                if (!isset($defaults[$key])) {
                    if ($category->is_menu && $category->menu_text === $entry['label']) {
                        $category->update(['is_menu' => false]);
                        $entries[$key]['paused'] = true;
                    }
                    continue;
                }
                [$label, $url] = $defaults[$key];
                if ($category->menu_text === $entry['label']) {
                    $category->menu_text = $label;
                }
                if ($entry['paused'] ?? false) {
                    $category->is_menu = true;
                }
                $category->link_url = $url;
                $category->save();
                $entries[$key] = ['id' => $category->id, 'label' => $label, 'url' => $url];
            }

            foreach (array_diff_key($defaults, $entries) as $key => [$label, $url]) {
                $slug = Str::slug($key);
                $existing = $categories->first(fn ($cat) => $cat->link_url === $url
                    || strcasecmp($cat->category_slug, $slug) === 0
                    || strcasecmp($cat->category_name, $label) === 0
                    || ($cat->is_menu && strcasecmp(trim($cat->menu_text ?? ''), $label) === 0));
                if ($existing) {
                    // Keep existing links and submenus; supply only a missing archive URL.
                    if ($existing->is_menu && in_array($existing->link_url, [null, '', '#'], true)) {
                        $existing->update(['link_url' => $url]);
                    }
                    continue;
                }
                $category = $profile->pageCategories()->create([
                    'category_name' => $label, 'category_slug' => $slug,
                    'is_menu' => true, 'menu_text' => $label, 'link_url' => $url,
                    'menu_order' => $key === 'home' && $categories->isNotEmpty()
                        ? min(0, $categories->min('menu_order')) - 1 : $order++,
                ]);
                $categories->put($category->id, $category);
                $entries[$key] = ['id' => $category->id, 'label' => $label, 'url' => $url];
            }

            $marker->fill([
                'key_group' => 'Navigation', 'value_type' => 'json',
                'value' => json_encode(compact('defaults', 'entries'), JSON_THROW_ON_ERROR),
            ])->save();

            return $entries;
        });
    }

    private function links(EntityProfile $profile, array $appearance): array
    {
        $type = strtolower(trim($profile->cachedData->entity_type));
        $category = strtolower(trim($profile->cachedData->entity_category));
        $club = $category === 'association' || ($category === '' && in_array($type, [
            'student club', 'club', 'teacher association', 'officer association', 'alumni association', 'association',
        ], true));
        $disabled = $appearance['homepage_sections_disabled'] ?? '[]';
        $disabled = json_decode($disabled, true) ?? explode(',', $disabled);
        $enabled = fn ($section) => !in_array($section, (array) $disabled, true);
        $features = json_decode($appearance['site_features'] ?? '', true);
        $hasLinks = $enabled('spotlight') && collect($features['links'] ?? [])->contains(fn ($link) =>
            filled($link['label'] ?? null) && is_string($link['url'] ?? null)
            && preg_match('~^https?://~i', $link['url']) && filter_var($link['url'], FILTER_VALIDATE_URL));
        $base = '/'.trim($profile->slug, '/');
        $links = ['home' => ['Home', $base]];
        $news = ['News', $base.'/news'];
        $notices = ['Notices', $base.'/notices'];
        $events = ['Events', $base.'/events'];

        if ($club) {
            $settings = json_decode($appearance['club_home'] ?? '', true);
            $label = $settings['nav_label'] ?? null;
            $links += compact('events', 'notices');
            if ($enabled('committee')) {
                $links['committee'] = [is_string($label) && filled($label) ? mb_substr(trim($label), 0, 240) : 'Committee', $base.'#committee'];
            }
            $links['news'] = $news;
            if ($hasLinks) {
                $links['services'] = ['Get involved', $base.'#services'];
            }
        } elseif (in_array($type, ['hall', 'residential hall', 'student hall', 'residence hall'], true)) {
            $links['notices'] = $notices;
            $links['personnel'] = ['Personnel', $base.'/personnel'];
            if ($hasLinks) {
                $links['services'] = ['Resident services', $base.'#services'];
            }
            $links += compact('news', 'events');
        } elseif ($type === 'faculty') {
            if ($enabled('spotlight') && ($hasLinks || (($features['faculty_departments'] ?? true)
                && EntityCache::where('parent_entity_id', $profile->entity_id)
                    ->whereIn(DB::raw('lower(entity_type)'), ['department', 'academic department', 'school', 'institute'])->exists()))) {
                $links['departments'] = ['Departments', $base.'#departments'];
            }
            $links['research'] = ['Research', $base.'/research'];
            $links += compact('news', 'notices', 'events');
        } else {
            $slugs = ['overview', 'about', 'message-from-the-chairman', 'message-from-the-head'];
            $page = $profile->staticPages()->whereIn('page_slug', $slugs)->where('page_status', 'Published')
                ->where(fn ($q) => $q->whereNull('published_at')->orWhere('published_at', '<=', now()))
                ->get(['page_slug', 'page_title', 'menu_text', 'is_menu'])
                ->sortBy(fn ($page) => array_search($page->page_slug, $slugs, true))->first();
            if ($page && !$page->is_menu) {
                $links['overview'] = [mb_substr($page->menu_text ?: $page->page_title, 0, 240), $base.'/pages/'.$page->page_slug];
            } elseif (!$page && $enabled('head_message')) {
                $links['overview'] = ['Overview', $base.'#overview'];
            }
            $links['faculties'] = ['Faculty directory', $base.'/faculties'];
            if (in_array($type, ['department', 'academic department', 'school', 'institute'], true)) {
                $links['academic-calendar'] = ['Academic calendar', $base.'/academic-calendar'];
            }
            $links += compact('news', 'notices');
            $links['events'] = ['Events & activities', $base.'/events'];
            return $links;
        }

        $links['campus-directory'] = ['Campus directory', '/'];
        return $links;
    }
}
