<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Snippet;

class SnippetController extends Controller
{
    /**
     * List published snippets for a given entity.
     * Accepts either entity_id or slug (slug resolution is optional).
     * Example: GET /api/v1/snippets?entity_id=10
     */
    public function index(Request $request)
    {
        if (!$request->filled('entity_id')) {
            return response()->json(['status' => 'error', 'message' => 'Missing entity_id'], 400);
        }

        $request->validate(['entity_id' => 'integer|min:1', 'snippet_id' => 'sometimes|integer|min:1']);

        $snippets = Snippet::query()
            ->when($request->has('snippet_id'),
                fn ($query) => $query->whereKey($request->integer('snippet_id'))->select('id', 'entity_id', 'status', 'content'),
                fn ($query) => $query->with('meta'))
            ->where('entity_id', $request->entity_id)
            ->where('status', 'Published')
            ->orderBy('id')
            ->get();

        return response()->json(['status' => 'success', 'data' => $snippets]);
    }
}
