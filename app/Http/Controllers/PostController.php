<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Post;

class PostController extends Controller
{
    /**
     * List published posts for a given entity.
     * Optional filters: category, tag, limit, search
     * Example: GET /api/v1/posts?entity_id=5&category=Notice
     */
    public function index(Request $request)
    {
        if (!$request->filled('entity_id')) {
            return response()->json(['status' => 'error', 'message' => 'Missing entity_id'], 400);
        }

        $entityId = $request->entity_id;
        $request->validate([
            'entity_id' => 'integer|min:1', 'limit' => 'nullable|integer|min:1|max:100',
            'page' => 'nullable|integer|min:1', 'search' => 'nullable|string|max:200',
            'category' => 'nullable|string|max:200', 'sort' => 'nullable|in:newest,oldest,title',
            'date_from' => 'nullable|date_format:Y-m-d',
            'date_to' => 'nullable|date_format:Y-m-d' . ($request->filled('date_from') ? '|after_or_equal:date_from' : ''),
            'subtype' => 'nullable|string|max:100', 'has_attachments' => 'nullable|boolean',
        ]);

        $query = Post::where('post_status', 'Published')
            ->where(function ($q) use ($entityId) {
                $q->where('owner_entity_id', $entityId)
                    ->orWhereHas('taggedEntities', function ($taggedQuery) use ($entityId) {
                        $taggedQuery->where('entity_id', $entityId)
                            ->where('status', 'Approved');
                    });
            });

        $includes = collect(explode(',', (string) $request->input('include')))
            ->map(fn (string $include) => trim($include));

        if ($includes->contains('attachments')) {
            $query->with(['attachments' => fn ($attachments) => $attachments->ordered()]);
        }

        if ($includes->contains('metadata')) {
            $query->with('metadata');
        }

        if ($request->filled('category')) {
            $query->whereIn('category', array_filter(array_map('trim', explode(',', $request->category))));
        }

        if ($request->filled('tag')) {
            $query->where('tags', 'like', '%' . $request->tag . '%');
        }

        if ($request->filled('search')) {
            $query->where(function ($q) use ($request) {
                $q->where('post_title', 'like', '%' . $request->search . '%')
                  ->orWhere('post_excerpt', 'like', '%' . $request->search . '%');
            });
        }

        if ($request->filled('date_from')) $query->whereDate('published_at', '>=', $request->date_from);
        if ($request->filled('date_to')) $query->whereDate('published_at', '<=', $request->date_to);
        if ($request->boolean('has_attachments')) $query->whereHas('attachments');
        if ($request->filled('subtype')) {
            $query->whereHas('metadata', fn ($meta) => $meta
                ->whereIn('meta_key', ['news_category', 'notice_type', 'notice_category', 'event_type', 'activity_category'])
                ->where('meta_value', $request->subtype));
        }
        match ($request->input('sort', 'newest')) {
            'oldest' => $query->orderBy('published_at'),
            'title' => $query->orderBy('post_title'),
            default => $query->orderByDesc('published_at'),
        };
        $query->orderByDesc('id');
        $limit = $request->input('limit', 10);

        $posts = $query->paginate($limit)->withQueryString();
        if ($includes->contains('metadata')) {
            $posts->getCollection()->each(fn (Post $post) => $this->appendMetadataValues($post));
        }

        return response()->json([
            'status' => 'success',
            'data' => $posts,
        ]);
    }

    /**
     * Show a single post by ID.
     * Example: GET /api/v1/post?id=123
     */
    public function show(Request $request)
    {
        if (!$request->filled('id')) {
            return response()->json(['status' => 'error', 'message' => 'Missing post id'], 400);
        }

        $post = Post::with(['attachments', 'metadata', 'taggedEntities'])
            ->where('id', $request->id)
            ->where('post_status', 'Published')
            ->first();

        if (!$post) {
            return response()->json(['status' => 'error', 'message' => 'Post not found'], 404);
        }

        $this->appendMetadataValues($post);

        return response()->json(['status' => 'success', 'data' => $post]);
    }

    private function appendMetadataValues(Post $post): void
    {
        $post->setAttribute('metadata_values', $post->metadata->pluck('meta_value', 'meta_key')->all());
    }
}
