<?php

namespace App\Http\Controllers\Entity;

use App\Http\Controllers\Controller;
use App\Http\Controllers\EntityController;
use App\Models\EntityProfile;
use App\Models\EntityCache;
use App\Services\ImsPersonnelCacheService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Validator;

class ProfileController extends Controller
{
    private const HALL_STATS = ['key_group' => 'Entity profile', 'setting_key' => 'hall_stats'];

    private function isHall(?string $type): bool
    {
        return in_array(strtolower(trim((string) $type)), ['hall', 'student hall', 'residential hall', 'residence hall'], true);
    }

    public function __construct(
        protected ImsPersonnelCacheService $personnelCacheService
    ) {
    }

    public function show(Request $request)
    {
        $entityId = $request->input('entity_id');

        if (!$entityId) {
            return response()->json([
                'success' => false,
                'message' => 'Entity ID is required.',
            ], 400);
        }

        try {
            $profile = EntityProfile::find($entityId);
            if (!$profile) {
                // Opening the editor must not publish a site or reserve its address.
                $response = Http::acceptJson()->connectTimeout(3)->timeout(8)
                    ->get(rtrim(config('ims.api_base_url'), '/').'/entities/'.(int) $entityId);
                $entity = $response->json('data') ?? $response->json();
                if (!$response->successful() || (int) ($entity['id'] ?? 0) !== (int) $entityId || !($entity['is_active'] ?? true)) {
                    return response()->json(['message' => 'Could not load this entity from IMS.'], 503);
                }
                $short = trim($entity['short_name'] ?? '');
                $slug = preg_match('/^[a-z0-9_-]+$/iD', $short) ? strtolower($short) : Str::slug($short ?: $entity['name']);
                if (!$slug || strlen($slug) > 50 || EntityProfile::where('slug', $slug)->exists()) {
                    $slug = 'entity-'.$entityId;
                }
                return response()->json(['success' => true, 'data' => [
                    'is_new' => true,
                    'directory_card_image_url' => null,
                    'entity_id' => $entityId, 'slug' => $slug,
                    'entity_name' => $entity['full_name'] ?? $entity['name'],
                    'full_name_bn' => $entity['full_name_bn'] ?? $entity['display_name_bn'] ?? null,
                    'description' => $entity['description'] ?? null,
                    'entity_short_name' => $short, 'entity_type' => data_get($entity, 'type.name'),
                    'entity_category' => data_get($entity, 'type.entity_category'),
                    'parent_entity_name' => data_get($entity, 'parent.full_name'),
                ]]);
            }

            $resolvedHeadPhotoUrl = $profile->head_info_photo_url;
            if (!$resolvedHeadPhotoUrl && $profile->head_personnel_id) {
                $resolvedHeadPhotoUrl = $this->personnelCacheService->resolvePhotoUrl((string) $profile->head_personnel_id);
            }

            // Get cached entity data
            $entityCache = EntityCache::where('entity_id', $entityId)->first();
            if (!$entityCache) {
                app(EntityController::class)->updateCache((int) $entityId);
                $entityCache = EntityCache::find($entityId);
            }

            // Prepare entity data with fallbacks
            $entityData = [
                'is_new' => false,
                'cached_data' => $entityCache,
                'entity_id' => $profile->entity_id,
                'establishment_date' => $profile->establishment_date?->toDateString(),
                'entity_introduction' => $profile->entity_introduction,
                'directory_card_image_url' => $profile->directory_card_image_url,
                'slug' => $profile->slug,
                'head_personnel_id' => $profile->head_personnel_id,
                'head_role_assignment_id' => $profile->head_role_assignment_id,
                'head_role_name' => $profile->head_role_name,
                'head_info_name' => $profile->head_info_name,
                'head_info_designation' => $profile->head_info_designation,
                'head_info_photo_url' => $resolvedHeadPhotoUrl,
                'head_message' => $profile->head_message,
            ];

            if ($this->isHall($entityCache?->entity_type)) {
                $raw = $profile->webSettings()->where(self::HALL_STATS)->value('value');
                $stats = json_decode($raw ?? '', true);
                $entityData['hall_stats'] = is_array($stats) ? array_filter($stats, 'is_scalar') : null;
            }

            if ($entityCache) {
                $entityData = array_merge($entityData, [
                    'entity_name' => $entityCache->full_name ?? $entityCache->name ?? 'Unknown Entity',
                    'entity_short_name' => $entityCache->short_name ?? null,
                    'entity_title' => $entityCache->title ?? null,
                    'entity_type' => $entityCache->entity_type ?? null,
                    'entity_category' => $entityCache->entity_category ?? null,
                    'parent_entity_id' => $entityCache->parent_entity_id ?? null,
                    'parent_entity_name' => $entityCache->parent_entity_name ?? null,
                    'logo_url' => $entityCache->logo_url ?? null,
                    'name' => $entityCache->name ?? null,
                    'full_name' => $entityCache->full_name ?? null,
                ]);
            } else {
                // Fallback when no cache exists
                $entityData = array_merge($entityData, [
                    'entity_name' => 'Unknown Entity',
                    'entity_short_name' => null,
                    'entity_title' => null,
                    'entity_type' => null,
                    'entity_category' => null,
                    'parent_entity_id' => null,
                    'parent_entity_name' => null,
                    'logo_url' => null,
                    'name' => null,
                    'full_name' => null,
                ]);
            }

            return response()->json([
                'success' => true,
                'data' => $entityData,
            ]);

        } catch (\Exception $e) {
            \Log::error('Error fetching entity profile', [
                'entity_id' => $entityId,
                'exception' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch entity profile.',
            ], 500);
        }
    }

    public function update(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'entity_id' => 'required|integer',
            'establishment_date' => 'nullable|date',
            'hall_stats' => 'sometimes|array:establishment_year,gender,rooms,residential_students,non_residential_students,foreign_students',
            'hall_stats.establishment_year' => 'nullable|integer|between:1000,'.now()->year,
            'hall_stats.gender' => 'nullable|in:Male,Female,Mixed',
            'hall_stats.rooms' => 'nullable|integer|min:0|max:999999',
            'hall_stats.residential_students' => 'nullable|integer|min:0|max:999999',
            'hall_stats.non_residential_students' => 'nullable|integer|min:0|max:999999',
            'hall_stats.foreign_students' => 'nullable|integer|min:0|max:999999',
            'entity_introduction' => 'nullable|string|max:2000',
            'directory_card_image_url' => 'nullable|string|max:2048|url:http,https',
            'slug' => 'required|string|max:50|alpha_dash',
            'head_personnel_id' => 'nullable|string',
            'head_role_assignment_id' => 'nullable|integer',
            'head_role_name' => 'nullable|string|max:240',
            'head_info_name' => 'nullable|string|max:240',
            'head_info_designation' => 'nullable|string|max:240',
            'head_info_photo_url' => 'nullable|string',
            'head_message' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $validated = $validator->validated();
        $entityId = $validated['entity_id'];

        try {
            // Check slug uniqueness (excluding current entity)
            $existingSlug = EntityProfile::where('slug', $validated['slug'])
                ->where('entity_id', '!=', $entityId)
                ->exists();

            if ($existingSlug) {
                return response()->json([
                    'success' => false,
                    'message' => 'This slug is already in use by another entity.',
                ], 422);
            }

            $profile = EntityProfile::find($entityId) ?? new EntityProfile();
            if ($profile->exists && $request->boolean('create_only')) {
                return response()->json(['message' => 'This profile already exists. Reload the appearance editor.'], 409);
            }
            $profile->entity_id = $entityId;
            $stats = $validated['hall_stats'] ?? null;
            unset($validated['entity_id'], $validated['hall_stats']);
            if ($stats !== null) {
                $type = EntityCache::find($entityId)?->entity_type;
                if (!$type) {
                    $ims = Http::acceptJson()->connectTimeout(3)->timeout(8)
                        ->get(rtrim(config('ims.api_base_url'), '/').'/entities/'.(int) $entityId);
                    $entity = $ims->json('data') ?? $ims->json();
                    if (!$ims->successful() || (int) ($entity['id'] ?? 0) !== (int) $entityId || !($entity['is_active'] ?? true)) {
                        return response()->json(['message' => 'Could not verify this hall with IMS.'], 503);
                    }
                    $type = data_get($entity, 'type.name');
                }
                if (!$this->isHall($type)) {
                    return response()->json(['message' => 'Hall statistics are only available for residential halls.'], 422);
                }
                $stats = collect($stats)->filter(fn ($value) => filled($value))
                    ->map(fn ($value, $key) => $key === 'gender' ? $value : (int) $value)->all();
                if (!empty($validated['establishment_date'])) {
                    unset($stats['establishment_year']);
                }
            }

            DB::transaction(function () use ($profile, $validated, $stats) {
                // Settings have no unique key. Serialize concurrent edits on the parent row.
                if ($stats !== null && $profile->exists) {
                    EntityProfile::lockForUpdate()->findOrFail($profile->getKey());
                }
                $profile->fill($validated)->save();
                if ($stats === null) {
                    return;
                }
                if ($stats === []) {
                    $profile->webSettings()->where(self::HALL_STATS)->delete();
                } else {
                    $profile->webSettings()->updateOrCreate(self::HALL_STATS, [
                        'value_type' => 'json',
                        'value' => json_encode($stats, JSON_THROW_ON_ERROR),
                    ]);
                }
            });

            return response()->json([
                'success' => true,
                'message' => 'Entity profile updated successfully.',
                'data' => $profile,
            ]);

        } catch (\Exception $e) {
            \Log::error('Error updating entity profile', [
                'entity_id' => $entityId,
                'exception' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to update entity profile.',
            ], 500);
        }
    }
}
