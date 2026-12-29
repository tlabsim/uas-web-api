<?php

namespace Tests\Feature;

use App\Models\Post;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PostTranslationTest extends TestCase
{
    private Post $post;
    private string $token;
    private string $public = '/api/posts/1/translations/bn';
    private string $editor = '/api/editor/posts/1/translations';
    private string $read = '/api/post?id=1&include=translation';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->token = str_repeat('a', 40);
        config(['services.post_translation_token' => $this->token]);
        Schema::create('entity_profiles', fn ($t) => $t->id('entity_id'));
        Schema::create('post_categories', fn ($t) => $t->id());
        DB::table('entity_profiles')->insert(['entity_id' => 6]);
        foreach (['0015_create_posts_table', '0016_create_postmeta_table', '0017_create_post_attachments_table',
            '0018_create_post_tagged_entities_table', '0048_create_post_translations'] as $name) {
            (require database_path("migrations/$name.php"))->up();
        }
        $this->post = Post::create(['owner_entity_id' => 6, 'category' => 'notice', 'post_status' => 'Published',
            'post_title' => 'Classes resume', 'post_content' => '<p>Classes resume tomorrow</p>', 'post_excerpt' => 'Notice']);
    }

    private function payload(): array
    {
        return ['source_hash' => $this->post->translationSource()['hash'], 'title' => 'ক্লাস শুরু',
            'content' => '<p onclick="bad()">আগামীকাল <strong>ক্লাস</strong> শুরু</p><script>bad()</script>',
            'excerpt' => 'বিজ্ঞপ্তি'];
    }

    private function curator(int $scope): void
    {
        config(['ims.sso_issuer' => 'https://issuer.test', 'ims.dashboard_client' => 'dashboard']);
        Http::fake(['issuer.test/*' => Http::response([
            'sub' => 'curator', 'client_id' => 'dashboard', 'name' => 'Editor', 'scopes' => ['roles.read', 'roles.act'],
            'db_roles' => [['module' => 'web_curator', 'assignment_id' => 7, 'scope_entity_id' => $scope]],
        ])]);
        $this->withToken('dashboard-token')->withHeader('X-IMS-Assignment', '7');
    }

    public function test_translation_is_sanitized_and_reused_only_for_matching_content(): void
    {
        $body = $this->payload();
        $this->getJson($this->read)->assertOk()->assertJsonPath('data.translation_source.language', 'en')
            ->assertJsonPath('data.translation', null);
        $this->postJson($this->public, $body)->assertForbidden();
        $this->withToken($this->token)->postJson($this->public, $body)->assertOk()
            ->assertJsonPath('data.content', '<p>আগামীকাল <strong>ক্লাস</strong> শুরু</p>')
            ->assertJsonPath('data.origin', 'machine');
        $this->postJson($this->public, ['title' => 'Retry'] + $body)->assertJsonPath('data.title', $body['title']);
        $this->post->incrementViewCount();
        $this->getJson($this->read)->assertJsonPath('data.translation.excerpt', $body['excerpt']);
        $this->getJson('/api/post?id=1')->assertJsonMissingPath('data.translation');
        $this->post->update(['post_excerpt' => 'Changed']);
        $this->getJson($this->read)->assertJsonPath('data.translation', null);
        $this->postJson($this->public, $body)->assertConflict();
        $this->postJson($this->public, $this->payload())->assertOk();
        $this->assertDatabaseCount('post_translations', 2);
    }

    public function test_original_remains_readable_without_the_translation_tables(): void
    {
        (require database_path('migrations/0048_create_post_translations.php'))->down();
        $this->getJson($this->read)->assertOk()
            ->assertJsonPath('data.post_title', 'Classes resume')
            ->assertJsonPath('data.translation', null)
            ->assertJsonPath('data.translation_source.language', 'en');
        $this->post->update(['post_status' => 'Withdrawn']);
        $this->getJson($this->read)->assertNotFound();
    }

    public function test_bengali_original_and_non_public_sources(): void
    {
        $this->post->update(['post_title' => 'সংবাদ', 'post_content' => '<p>বিশ্ববিদ্যালয়ের সংবাদ</p>', 'post_excerpt' => null]);
        $data = ['title' => 'News', 'content' => '<p>University news</p>', 'excerpt' => null] + $this->payload();
        $this->withToken($this->token)->postJson($this->public, $data)->assertUnprocessable();
        $path = '/api/posts/1/translations/en';
        $this->postJson($path, $data)->assertOk();
        $this->getJson($this->read)->assertJsonPath('data.translation.source_language', 'bn')
            ->assertJsonPath('data.translation.content', $data['content']);
        foreach ([['post_status' => 'Draft'], ['post_status' => 'Withdrawn'],
            ['post_status' => 'Published', 'published_at' => now()->addDay()]] as $change) {
            $this->post->update($change);
            $this->getJson($this->read)->assertNotFound();
            $this->postJson($path, $data)->assertNotFound();
            $this->postJson($path.'/suggestions', ['translation_id' => 1, 'suggestion' => 'Correction'])->assertNotFound();
        }
    }

    public function test_reader_notes_are_private_and_reviews_survive_retries(): void
    {
        $body = $this->payload();
        $this->postJson($this->public, $body, ['Authorization' => 'Bearer '.$this->token])->assertOk();
        $this->postJson($this->public.'/suggestions', ['translation_id' => 1, 'suggestion' => 'Private feedback'])->assertCreated();
        $this->getJson($this->read)->assertDontSee('Private feedback');
        $this->getJson($this->editor)->assertUnauthorized();
        $this->curator(6);
        $this->getJson($this->editor)->assertOk()->assertJsonPath('data.suggestions.data.0.suggestion', 'Private feedback')
            ->assertJsonPath('data.original.post_title', 'Classes resume');
        $this->getJson('/api/editor/posts')->assertOk()->assertJsonPath('data.data.0.translation_suggestions_count', 1)
            ->assertDontSee('Private feedback');
        $review = ['revision' => 1, 'title' => 'আগামীকাল ক্লাস শুরু'] + $body;
        $this->putJson($this->editor.'/bn', $review)->assertOk()->assertJsonPath('data.revision', 2);
        $this->putJson($this->editor.'/bn', $review)->assertConflict();
        $this->deleteJson('/api/editor/posts/1/translation-suggestions/1')->assertOk();
        $this->assertDatabaseCount('post_translation_suggestions', 0);
        $this->withToken($this->token)->postJson($this->public, $body)->assertJsonPath('data.origin', 'reviewed');
        $this->getJson($this->read)->assertJsonPath('data.translation.title', $review['title'])
            ->assertJsonMissingPath('data.translation.reviewed_by');
        $this->assertDatabaseCount('post_translations', 1);
    }

    public function test_only_owner_curators_can_review(): void
    {
        $this->curator(7);
        $this->getJson($this->editor)->assertNotFound();
        $this->putJson($this->editor.'/bn', ['revision' => 0] + $this->payload())->assertNotFound();
        $this->assertDatabaseCount('post_translations', 0);
    }
}
