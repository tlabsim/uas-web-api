<?php

namespace App\Http\Controllers;

use App\Models\Post;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Mews\Purifier\Facades\Purifier;

class PostTranslationController extends Controller
{
    public function store(Request $request, int $id, string $language): JsonResponse
    {
        $token = (string) config('services.post_translation_token');
        abort_unless(strlen($token) >= 32 && hash_equals($token, (string) $request->bearerToken()), 403);

        return $this->save($request, $id, $language, null);
    }

    public function review(Request $request, int $id, string $language): JsonResponse
    {
        return $this->save($request, $id, $language, $this->scope($request));
    }

    private function save(Request $request, int $id, string $language, ?int $scope): JsonResponse
    {
        $data = $request->validate([
            'source_hash' => ['required', 'string', 'size:64'],
            'revision' => $scope ? 'required|integer|min:0' : 'prohibited',
            'title' => 'required|string|max:4000',
            'content' => 'present|nullable|string|max:1000000',
            'excerpt' => 'present|nullable|string|max:12000',
        ]);
        $html = Purifier::clean($data['content'] ?? '', 'rich');

        return DB::transaction(function () use ($request, $id, $language, $scope, $data, $html) {
            // Serialize first writes and source edits, without locking during model inference.
            $post = Post::query()->when($scope,
                fn ($query) => $query->where('owner_entity_id', $scope),
                fn ($query) => $query->publiclyVisible()
            )->lockForUpdate()->findOrFail($id);
            $source = $post->translationSource();
            abort_if($source['hash'] !== $data['source_hash'], 409, 'The original post changed.');
            abort_if($language === $source['language'], 422, 'Choose the other language.');
            abort_if(filled(strip_tags($post->post_content)) && blank(strip_tags($html)), 422, 'Missing translated body.');
            abort_if(filled($post->post_excerpt) && blank($data['excerpt']), 422, 'Missing translated excerpt.');

            $translation = $post->translations()->firstOrNew(['language' => $language, 'source_hash' => $source['hash']]);
            if (!$scope && $translation->exists) {
                return response()->json(['status' => 'success', 'data' => $translation]);
            }
            if ($scope) {
                abort_if((int) $data['revision'] !== (int) $translation->revision, 409, 'Translation changed. Reload before saving.');
                $translation->reviewed_by = $request->attributes->get('ims_user')['id'];
            }
            $translation->source_language = $source['language'];
            $translation->revision = (int) $translation->revision + 1;
            $translation->title = $data['title'];
            $translation->content = $html;
            $translation->excerpt = $data['excerpt'];
            $translation->save();

            return response()->json(['status' => 'success', 'data' => $translation]);
        });
    }

    public function suggest(Request $request, int $id, string $language): JsonResponse
    {
        $data = $request->validate([
            'translation_id' => 'required|integer|min:1',
            'suggestion' => 'required|string|min:5|max:2000',
        ]);
        $post = Post::publiclyVisible()->findOrFail($id);
        $translation = $post->translations()->where('language', $language)
            ->where('source_hash', $post->translationSource()['hash'])->findOrFail($data['translation_id']);
        DB::table('post_translation_suggestions')->insert([
            'translation_id' => $translation->id,
            'suggestion' => $data['suggestion'],
        ]);

        return response()->json(['status' => 'success'], 201);
    }

    public function index(Request $request, int $id): JsonResponse
    {
        $post = Post::where('owner_entity_id', $this->scope($request))->findOrFail($id);
        $source = $post->translationSource();
        $translations = $post->translations()->where('source_hash', $source['hash'])->get();
        $suggestions = DB::table('post_translation_suggestions')
            ->whereIn('translation_id', $translations->modelKeys())->orderByDesc('id')->paginate(20);

        $original = $post->only(['post_title', 'post_content', 'post_excerpt', 'post_status']);

        return response()->json(['status' => 'success', 'data' => compact('original', 'source', 'translations', 'suggestions')]);
    }

    public function dismiss(Request $request, int $id, int $suggestion): JsonResponse
    {
        $post = Post::where('owner_entity_id', $this->scope($request))->findOrFail($id);
        $deleted = DB::table('post_translation_suggestions')->where('id', $suggestion)
            ->whereIn('translation_id', $post->translations()->where('source_hash', $post->translationSource()['hash'])->select('id'))->delete();
        abort_unless($deleted, 404);

        return response()->json(['status' => 'success']);
    }

    private function scope(Request $request): int
    {
        $scope = (int) $request->attributes->get('current_role_scope');
        abort_unless($scope > 0 && !empty($request->attributes->get('ims_user')['id']), 403);

        return $scope;
    }
}
