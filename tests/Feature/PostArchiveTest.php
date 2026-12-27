<?php

namespace Tests\Feature;

use App\Http\Controllers\PostController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PostArchiveTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('posts', function (Blueprint $table) {
            $table->id(); $table->integer('owner_entity_id');
            foreach (['post_title', 'post_excerpt', 'category', 'post_status'] as $field) $table->string($field);
            $table->timestamp('published_at'); $table->timestamps(); $table->softDeletes();
        });
        Schema::create('post_tagged_entities', function (Blueprint $table) {
            $table->id(); $table->integer('post_id'); $table->integer('entity_id'); $table->string('status');
        });
        Schema::create('postmeta', function (Blueprint $table) {
            $table->id(); $table->integer('post_id'); $table->string('meta_key'); $table->string('meta_value');
            $table->timestamps(); $table->softDeletes();
        });
        Schema::create('post_attachments', function (Blueprint $table) {
            $table->id(); $table->integer('post_id'); $table->string('attachment_uri');
            $table->string('file_name'); $table->integer('file_size'); $table->integer('sort_order');
            $table->timestamps(); $table->softDeletes();
        });
        Route::get('/test-post-archive', [PostController::class, 'index']);
    }

    public function test_combined_events_paginate_beyond_120_and_do_not_leak_drafts_or_other_entities(): void
    {
        for ($id = 1; $id <= 150; $id++) {
            DB::table('posts')->insert(['id' => $id, 'owner_entity_id' => 6,
                'post_title' => sprintf('Event %03d', $id), 'post_excerpt' => 'Details',
                'category' => $id % 2 ? 'event' : 'activity', 'post_status' => 'Published',
                'published_at' => '2026-10-01 00:00:00']);
        }
        DB::table('posts')->insert([
            ['id' => 151, 'owner_entity_id' => 7, 'post_title' => 'Other entity', 'post_excerpt' => '', 'category' => 'event', 'post_status' => 'Published', 'published_at' => '2026-10-01'],
            ['id' => 152, 'owner_entity_id' => 6, 'post_title' => 'Private draft', 'post_excerpt' => '', 'category' => 'event', 'post_status' => 'Draft', 'published_at' => '2026-10-01'],
        ]);
        $this->getJson('/test-post-archive?entity_id=6&category=event,activity&sort=title&limit=12&page=11')
            ->assertOk()->assertJsonPath('data.total', 150)->assertJsonPath('data.current_page', 11)
            ->assertJsonPath('data.data.0.post_title', 'Event 121')->assertJsonCount(12, 'data.data');
        $this->getJson('/test-post-archive?entity_id=6&category=activity')->assertOk()->assertJsonPath('data.total', 75);
    }

    public function test_notice_topic_search_dates_and_attachment_filters_work_together(): void
    {
        DB::table('posts')->insert([
            ['id' => 1, 'owner_entity_id' => 6, 'post_title' => 'Exam schedule', 'post_excerpt' => '', 'category' => 'notice', 'post_status' => 'Published', 'published_at' => '2026-10-01'],
            ['id' => 2, 'owner_entity_id' => 6, 'post_title' => 'Exam results', 'post_excerpt' => '', 'category' => 'notice', 'post_status' => 'Published', 'published_at' => '2026-09-01'],
        ]);
        DB::table('postmeta')->insert(['post_id' => 1, 'meta_key' => 'notice_type', 'meta_value' => 'Academic']);
        DB::table('post_attachments')->insert(['post_id' => 1, 'attachment_uri' => 'https://example.edu/exam.pdf', 'file_name' => 'exam.pdf', 'file_size' => 1024, 'sort_order' => 0]);
        $this->getJson('/test-post-archive?entity_id=6&category=notice&search=Exam&date_from=2026-10-01&date_to=2026-10-13&subtype=Academic&has_attachments=1&include=attachments,metadata')
            ->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.data.0.metadata_values.notice_type', 'Academic')
            ->assertJsonPath('data.data.0.attachments.0.url', 'https://example.edu/exam.pdf');
        $this->getJson('/test-post-archive?entity_id=6&sort=invalid')->assertUnprocessable();
        $this->getJson('/test-post-archive?entity_id=6&limit=10000')->assertUnprocessable();
        $this->getJson('/test-post-archive?entity_id=6&date_from=2026-10-13&date_to=2026-10-01')->assertUnprocessable();
    }
}
