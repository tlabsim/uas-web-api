<?php

namespace Tests\Feature;

use App\Models\Snippet;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SnippetPublishTest extends TestCase
{
    public function test_publish_only_changes_the_status_of_an_owned_draft_once(): void
    {
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        (require database_path('migrations/0028_create_snippets_table.php'))->up();
        $draft = Snippet::create([
            'entity_id' => 6, 'name' => 'Test', 'slug' => 'test', 'status' => 'Draft',
            'content' => '<p>Original</p>', 'content_last_edited_at' => now()->subDay(),
        ])->refresh();
        $url = "/api/editor/snippets/{$draft->id}/publish";
        $this->withoutMiddleware();
        $this->postJson($url, ['entity_id' => 6])->assertForbidden();
+        $this->app['router']->matched(function ($event) {
            $event->request->attributes->set('current_role_scope', 6);
        });

        $other = $draft->replicate()->fill(['entity_id' => 7, 'slug' => 'other']);
        $other->save();
        $this->postJson("/api/editor/snippets/{$other->id}/publish")->assertNotFound();
        $this->assertSame('Draft', $other->refresh()->status);

        $this->postJson($url, ['content' => 'Changed'])->assertOk()->assertJsonPath('status', 'success');
        $published = $draft->fresh();
        $this->assertSame('Published', $published->status);
        $this->assertSame($draft->content, $published->content);
        $this->assertSame($draft->content_last_edited_at, $published->content_last_edited_at);
        $this->assertNotNull($published->published_at);
        $this->travel(1)->hour();
        $this->postJson($url)->assertStatus(409);
        $this->assertSame($published->published_at, $published->fresh()->published_at);
    }
}
