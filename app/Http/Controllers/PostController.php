<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use App\Models\Post;
use App\Models\PostMeta;

class PostController extends Controller
{
    /**
     * List published posts for a given entity.
     * also_owned_by adds public posts owned by other units, not their incoming tags.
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
            'also_owned_by' => ['sometimes', 'string', 'max:2000', 'regex:/^[1-9][0-9]*(?:,[1-9][0-9]*)*$/D'],
            'ownership' => 'sometimes|in:primary,additional',
            'faculty_feed' => 'sometimes|boolean',
            'page' => 'nullable|integer|min:1', 'search' => 'nullable|string|max:200',
            'category' => 'nullable|string|max:200', 'sort' => 'nullable|in:newest,oldest,title',
            'event_window' => 'sometimes|in:upcoming,recent',
            'date_from' => 'nullable|date_format:Y-m-d',
            'date_to' => 'nullable|date_format:Y-m-d' . ($request->filled('date_from') ? '|after_or_equal:date_from' : ''),
            'subtype' => 'nullable|string|max:100', 'has_attachments' => 'nullable|boolean',
        ]);

        $additional = $request->filled('also_owned_by') ? explode(',', $request->input('also_owned_by')) : [];
        $ownership = $request->input('ownership');
        $additional = array_diff($additional, [$entityId]);
        $facultyFeed = $request->boolean('faculty_feed');
        $approvedTag = fn ($tags) => $tags->where('entity_id', $entityId)->where('status', 'Approved');

        // EXISTS keeps one row per post even when its owner also tagged the faculty.
        $query = Post::publiclyVisible()
            ->where(function ($q) use ($entityId, $additional, $ownership, $facultyFeed, $approvedTag) {
                if ($ownership !== 'additional') {
                    $q->where('owner_entity_id', $entityId);
                }
                if ($ownership !== 'primary') {
                    $q->orWhere(function ($children) use ($additional, $facultyFeed, $approvedTag) {
                        $children->whereIn('owner_entity_id', $additional);
                        if ($facultyFeed) {
                            $children->where(fn ($allowed) => $allowed
                                ->whereRaw('LOWER(category) NOT IN (?, ?, ?)', ['news', 'notice', 'notices'])
                                ->orWhereHas('taggedEntities', $approvedTag));
                        }
                    });
                }
                if (!$ownership) {
                    $q->orWhereHas('taggedEntities', $approvedTag);
                }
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
        if ($request->filled('event_window')) {
            $this->orderEvents($query, $request->input('event_window') === 'upcoming');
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

    // Event dates are campus-local, unlike publication timestamps. Filter before pagination.
    private function orderEvents(\Illuminate\Database\Eloquent\Builder $query, bool $upcoming): void
    {
        $schedule = PostMeta::query()->select('post_id')->groupBy('post_id');
        $fields = ['event_start_date', 'event_start_time', 'event_end_date', 'event_end_time'];
        foreach ($fields as $field) {
            $schedule->selectRaw("MAX(CASE WHEN meta_key = ? THEN NULLIF(meta_value, '') END) AS $field", [$field]);
        }
        $schedule->whereIn('meta_key', $fields);
        $now = now('Asia/Dhaka');
        $end = 'COALESCE(event_end_date, event_start_date)';
        $query->select('posts.*')
            ->joinSub($schedule, 'schedule', 'schedule.post_id', '=', 'posts.id')
            ->whereIn('category', ['event', 'activity'])
            ->whereNotNull('event_start_date')
            ->where(function ($dates) use ($end, $now, $upcoming) {
                $dates->whereRaw("$end ".($upcoming ? '>' : '<').' ?', [$now->toDateString()])
                    ->orWhere(fn ($today) => $today->whereRaw("$end = ?", [$now->toDateString()])
                        ->whereRaw("COALESCE(event_end_time, '23:59') ".($upcoming ? '>=' : '<').' ?', [$now->format('H:i')]));
            });
        if ($upcoming) {
            $query->orderBy('event_start_date')->orderBy('event_start_time');
        } else {
            $query->orderByRaw("$end DESC")->orderByDesc('event_end_time')->orderByDesc('event_start_date');
        }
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
            ->publiclyVisible()
            ->first();

        if (!$post) {
            return response()->json(['status' => 'error', 'message' => 'Post not found'], 404);
        }

        $this->appendMetadataValues($post);

        if ($request->input('include') === 'translation') {
            $source = $post->translationSource();
            $post->setAttribute('translation_source', $source);
            try {
                $translation = $post->translations()
                    ->where('source_hash', $source['hash'])
                    ->where('language', $source['language'] === 'en' ? 'bn' : 'en')->first();
            } catch (QueryException $exception) {
                // The published original remains readable during a translation-store outage.
                report($exception);
                $translation = null;
            }
            $post->setRelation('translation', $translation);
        }

        return response()->json(['status' => 'success', 'data' => $post]);
    }

    private function appendMetadataValues(Post $post): void
    {
        $post->setAttribute('metadata_values', $post->metadata->pluck('meta_value', 'meta_key')->all());
    }
}
