<?php

namespace App\Http\Controllers;

use App\Models\PersonnelProfile;
use App\Models\Publication;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PublicationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'q' => 'nullable|string|max:150',
            'type' => 'nullable|string|max:50',
            'year' => 'nullable|integer|between:1000,9999',
            'page' => 'nullable|integer|min:1|max:100000',
        ]);

        // A public profile can predate its IMS cache row. Exclude known non-teachers.
        $profiles = PersonnelProfile::query()->whereNotNull('researcher_id')
            ->whereDoesntHave('cache', fn ($cache) => $cache->where('personnel_type', '!=', 'Teacher'));
        $catalog = Publication::query()->whereNull('deleted_at')
            ->whereHas('authors', fn ($authors) => $authors->where('show_in_profile', true)
                ->whereIn('internal_author_id', (clone $profiles)->select('researcher_id')));

        $types = (clone $catalog)->distinct()->orderBy('type')->pluck('type');
        $years = (clone $catalog)->selectRaw('substr(publication_date, 1, 4) as year')
            ->distinct()->orderByDesc('year')->pluck('year');
        $metaKeys = ['journal', 'conference_name', 'book_title', 'venue', 'publisher', 'doi'];
        if ($request->filled('q')) {
            $term = '%'.trim($filters['q']).'%';
            $catalog->where(fn ($query) => $query->where('title', 'like', $term)
                ->orWhere('keywords', 'like', $term)
                ->orWhereHas('authors', fn ($authors) => $authors->where('author_name', 'like', $term))
                ->orWhereHas('meta', fn ($meta) => $meta->whereIn('meta_key', $metaKeys)->where('meta_value', 'like', $term)));
        }
        if ($request->filled('type')) {
            $catalog->where('type', $filters['type']);
        }
        if ($request->filled('year')) {
            $catalog->whereYear('publication_date', $filters['year']);
        }

        $page = $catalog->with([
            'authors' => fn ($authors) => $authors->orderBy('sl'),
            'meta' => fn ($meta) => $meta->whereIn('meta_key', $metaKeys),
        ])->orderByDesc('publication_date')->orderByDesc('id')->paginate(15);
        $ids = $page->getCollection()->flatMap->authors->where('show_in_profile', true)
            ->pluck('internal_author_id')->filter()->unique();
        $people = $profiles->whereIn('researcher_id', $ids)->pluck('personnel_id', 'researcher_id');

        $items = $page->getCollection()->map(function ($paper) use ($people) {
            $meta = $paper->meta->pluck('meta_value', 'meta_key')->filter();
            return [
                'title' => $paper->title,
                'type' => $paper->type,
                'year' => $paper->publication_date->year,
                'venue' => $meta['journal'] ?? $meta['conference_name'] ?? $meta['book_title'] ?? $meta['venue'] ?? $meta['publisher'] ?? null,
                'doi' => $meta['doi'] ?? null,
                'link_url' => $paper->link_url,
                'authors' => $paper->authors->map(fn ($author) => [
                    'name' => $author->author_name,
                    'profile' => $author->show_in_profile ? $people->get($author->internal_author_id) : null,
                ]),
            ];
        });

        return response()->json(['data' => [
            'items' => $items, 'types' => $types, 'years' => $years,
            'total' => $page->total(), 'page' => $page->currentPage(), 'last_page' => $page->lastPage(),
        ]]);
    }

    /**
     * Show a single publication by ID.
     * Input: ?id
     * Example: GET /api/v1/publication?id=123
     */
    public function show(Request $request)
    {
        if (!$request->filled('id')) {
            return response()->json(['status' => 'error', 'message' => 'Missing publication ID'], 400);
        }

        $publication = Publication::with(['authors', 'meta'])
            ->find($request->id);

        if (!$publication) {
            return response()->json(['status' => 'error', 'message' => 'Publication not found'], 404);
        }

        return response()->json(['status' => 'success', 'data' => $publication]);
    }
}
