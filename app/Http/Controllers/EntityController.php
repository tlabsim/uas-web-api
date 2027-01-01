<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use App\Models\EntityProfile;
use App\Models\EntityCache;
use App\Models\EntityWebSetting;
use App\Models\EntityPageCategory;
use App\Services\ImsPersonnelCacheService;
use App\Services\TemplateNavigation;

class EntityController extends Controller
{
    public function __construct(
        protected ImsPersonnelCacheService $personnelCacheService
    ) {
    }

    /**
     * List all entities (optionally filtered by type or category).
     * Example: GET /api/v1/entities?type=Department
     */
    public function index(Request $request)
    {
        $last = EntityCache::max('updated_at');
        if (!$last || now()->subMinutes((int) config('ims.cache_update_threshold', 10))->gt($last)
            || EntityCache::count() !== EntityProfile::count()) {
            $this->updateCache();
        }

        $entities = EntityProfile::with('cachedData')
            ->whereHas('cachedData', function ($query) use ($request) {
                $query->whereNotNull('entity_id');

                if ($request->filled('type')) {
                    $query->where('entity_type', $request->type);
                }

                if ($request->filled('category')) {
                    $query->where('entity_category', $request->category);
                }

                $query->orderBy('entity_order');
            })->get();

        if ($request->boolean('diary')) {
            $heroes = EntityWebSetting::whereIn('entity_id', $entities->pluck('entity_id'))
                ->whereIn('setting_key', ['website-hero-image', 'website-hero-bg-type'])
                ->whereIn('key_group', ['Website appearance', 'website_appearance'])
                ->get(['entity_id', 'setting_key', 'value'])->groupBy('entity_id');
            foreach ($entities as $entity) {
                $appearance = $heroes->get($entity->entity_id, collect())->pluck('value', 'setting_key');
                $entity->hero_image_url = $appearance->get('website-hero-bg-type', 'image') === 'image'
                    ? $appearance->get('website-hero-image') : null;
            }
        }

        return response()->json([
            'status' => 'success',
            'data' => $entities
        ]);
    }

    public function updateCache($entityId = null)
    {
        $profiles = EntityProfile::when($entityId, fn ($q) => $q->whereKey($entityId))->pluck('entity_id')->flip();
        if ($profiles->isEmpty()) {
            return response()->json(['status' => 'error', 'message' => 'No entities found'], 404);
        }

        $endpoint = rtrim(config('ims.api_base_url'), '/') . '/entities';
        try {
            $page = 1;
            do {
                $client = Http::acceptJson()->connectTimeout(3)->timeout(8);
                $payload = ($entityId ? $client->get($endpoint.'/'.$entityId)
                    : $client->get($endpoint, ['is_active' => 1, 'per_page' => 100, 'page' => $page]))
                    ->throw()->json();
                $items = $entityId ? [$payload['data'] ?? $payload] : ($payload['data'] ?? []);
                foreach ($items as $item) {
                    $id = $item['id'] ?? null;
                    if (!$profiles->has($id) || empty($item['type']['name']) || empty($item['name'])) continue;
                    $fields = [
                        'entity_type' => $item['type']['name'],
                        'entity_category' => $item['type']['entity_category'] ?? 'Other',
                        'parent_entity_id' => $item['parent']['id'] ?? $item['parent_entity'] ?? null,
                        'display_name' => $item['full_name'] ?? $item['display_name'] ?? null,
                        'display_name_bn' => $item['full_name_bn'] ?? $item['display_name_bn'] ?? null,
                        'logo_url' => $item['logo_src'] ?? $item['logo_url'] ?? null,
                    ] + array_intersect_key($item, array_flip([
                        'name', 'name_bn', 'short_name', 'short_name_bn', 'title', 'title_bn', 'description', 'entity_order',
                    ]));
                    // List responses omit parent details and addresses; don't erase the detail cache.
                    if ($entityId || array_key_exists('address', $item)) {
                        $fields['address'] = $item['address'] ?? null;
                        $fields['address_synced_at'] = now();
                    }
                    if (array_key_exists('parent', $item)) {
                        $fields['parent_entity_name'] = $item['parent']['full_name'] ?? null;
                    }
                    EntityCache::updateOrCreate(['entity_id' => $id], $fields);
                }
            } while (!$entityId && ++$page <= ($payload['meta']['last_page'] ?? 1));
        } catch (\Illuminate\Http\Client\ConnectionException|\Illuminate\Http\Client\RequestException $error) {
            report($error);
            return response()->json(['status' => 'error', 'message' => 'IMS unavailable'], 503);
        }
        return response()->json(['status' => 'success', 'message' => 'Cache updated successfully']);
    }

    /**
     * Show a specific entity by entity_id or slug.
     * Example: GET /api/v1/entity?entity_id=5 or ?slug=cste
     */
    public function show(Request $request)
    {
        if ($request->filled('entity_id')) {
            // See if cached data exists and not older than ims.cache_update_threshold in minutes


            $cachedData = EntityCache::where('entity_id', $request->entity_id)->first();
            $profile = EntityProfile::with('cachedData')->find($request->entity_id);
        } elseif ($request->filled('slug')) {
            $profile = EntityProfile::with('cachedData')->where('slug', $request->slug)->first();
        } else {
            return response()->json(['status' => 'error', 'message' => 'Missing entity_id or slug'], 400);
        }

        if (!$profile) {
            return response()->json(['status' => 'error', 'message' => 'Entity not found'], 404);
        }

        $cacheThreshold = (int) config('ims.cache_update_threshold', 15);
        $addressSyncedAt = $profile->cachedData?->address_synced_at;
        if (!$addressSyncedAt || $addressSyncedAt->diffInMinutes(now()) > $cacheThreshold) {
            $this->updateCache((int) $profile->entity_id);
            $profile->load('cachedData');
        }

        if (!$profile->head_info_photo_url && $profile->head_personnel_id) {
            $profile->setAttribute(
                'head_info_photo_url',
                $this->personnelCacheService->resolvePhotoUrl((string) $profile->head_personnel_id)
            );
        }

        return response()->json(['status' => 'success', 'data' => $profile]);
    }
    

    /**
     * Get menu categories and subcategories for an entity.
     * Example: GET /api/v1/entity/menus?entity_id=5
     */
    public function menus(Request $request)
    {
        $entityId = $request->entity_id;

        if (!$entityId) {
            return response()->json(['status' => 'error', 'message' => 'Missing entity_id'], 400);
        }

        app(TemplateNavigation::class)->ensure((int) $entityId);
        $categories = EntityPageCategory::with('subcategories')
            ->where('entity_id', $entityId)
            ->orderBy('menu_order')
            ->get();

        return response()->json(['status' => 'success', 'data' => $categories]);
    }

    /**
     * Return public web settings (key-value pairs) for the entity.
     * Example: GET /api/v1/entity/settings?entity_id=5
     */
    public function settings(Request $request)
    {
        $entityId = $request->entity_id;

        if (!$entityId) {
            return response()->json(['status' => 'error', 'message' => 'Missing entity_id'], 400);
        }

        $settings = EntityWebSetting::where('entity_id', $entityId)
            ->where('setting_key', '!=', TemplateNavigation::STATE)->get();

        $grouped = $settings->groupBy('key_group')->map(function ($group) {
            $values = $group->pluck('value', 'setting_key');
            if ($values->has('club_home')) {
                $club = json_decode($values['club_home'] ?? '', true);
                $disabled = json_decode($values['homepage_sections_disabled'] ?? '[]', true);
                $disabled = is_array($disabled) ? $disabled : [];
                if (!is_array($club)) {
                    $values->forget('club_home');
                } else {
                    if (in_array('committee', $disabled, true)
                        || (!empty($club['until']) && $club['until'] < now('Asia/Dhaka')->toDateString())) {
                        unset($club['members'], $club['term'], $club['until']);
                    }
                    $club['custom'] = collect($club['custom'] ?? [])->except($disabled)->all();
                    $values['club_home'] = json_encode($club);
                }
            }
            if ($values->has('site_features')) {
                $features = json_decode($values['site_features'], true);
                $today = now('Asia/Dhaka')->toDateString();
                if (!is_array($features)) {
                    $values->forget('site_features');
                } elseif (($features['notice_enabled'] ?? false) !== true
                    || (!empty($features['notice_from']) && $features['notice_from'] > $today)
                    || (!empty($features['notice_until']) && $features['notice_until'] < $today)) {
                    unset($features['notice_text'], $features['notice_url']);
                    $values['site_features'] = json_encode($features);
                }
            }
            return $values;
        });

        return response()->json(['status' => 'success', 'data' => $grouped]);
    }
}
