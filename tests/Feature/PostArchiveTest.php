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
            $table->string('public_key')->nullable(); $table->string('mime_type')->nullable();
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
            ['id' => 153, 'owner_entity_id' => 6, 'post_title' => 'Scheduled', 'post_excerpt' => '', 'category' => 'event', 'post_status' => 'Published', 'published_at' => now()->addDay()],
            ['id' => 152, 'owner_entity_id' => 6, 'post_title' => 'Private draft', 'post_excerpt' => '', 'category' => 'event', 'post_status' => 'Draft', 'published_at' => '2026-10-01'],
        ]);
        $this->getJson('/test-post-archive?entity_id=6&category=event,activity&sort=title&limit=12&page=11')
            ->assertOk()->assertJsonPath('data.total', 150)->assertJsonPath('data.current_page', 11)
            ->assertJsonPath('data.data.0.post_title', 'Event 121')->assertJsonCount(12, 'data.data');
        $this->getJson('/test-post-archive?entity_id=6&category=activity')->assertOk()->assertJsonPath('data.total', 75);
    }

    public function test_event_windows_use_local_schedule_before_pagination_and_keep_public_scope(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-02 01:00 Asia/Dhaka'));
        foreach ([1 => '03', 2 => '04', 3 => '01', 4 => '02', 5 => '02', 6 => '02', 7 => '01'] as $id => $day) {
            DB::table('posts')->insert(['id' => $id, 'owner_entity_id' => $id === 6 ? 9 : 6,
                'post_title' => "Event $id", 'post_excerpt' => '', 'category' => 'event',
                'post_status' => $id === 5 ? 'Draft' : 'Published', 'published_at' => "2026-10-0$id"]);
            DB::table('postmeta')->insert(['post_id' => $id, 'meta_key' => 'event_start_date', 'meta_value' => "2026-11-$day"]);
        }
        DB::table('postmeta')->insert([
            ['post_id' => 3, 'meta_key' => 'event_end_date', 'meta_value' => '2026-11-02'],
            ['post_id' => 4, 'meta_key' => 'event_end_time', 'meta_value' => '00:30'],
        ]);
        $path = '/test-post-archive?entity_id=6&include=metadata&event_window=';
        $this->getJson($path.'upcoming&limit=2')->assertOk()->assertJsonPath('data.total', 3)
            ->assertJsonPath('data.data.0.id', 3)->assertJsonPath('data.data.1.id', 1);
        $this->getJson($path.'recent')->assertOk()->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.data.0.id', 4)->assertJsonPath('data.data.1.id', 7);
        $this->getJson($path.'invalid')->assertUnprocessable();
    }

    public function test_faculty_archive_counts_each_owner_once_before_pagination(): void
    {
        foreach ([1 => 3, 2 => 6, 3 => 11, 4 => 12, 5 => 12, 6 => 6, 7 => 11, 8 => 12] as $id => $owner) {
            DB::table('posts')->insert(['id' => $id, 'owner_entity_id' => $owner,
                'post_title' => "Story $id", 'post_excerpt' => '', 'category' => 'news',
                'post_status' => $id === 6 ? 'Draft' : 'Published',
                'published_at' => $id === 7 ? now()->addDay() : now()->subDay()]);
        }
        DB::table('post_tagged_entities')->insert([
            ['post_id' => 2, 'entity_id' => 3, 'status' => 'Approved'],
            ['post_id' => 4, 'entity_id' => 3, 'status' => 'Approved'],
            ['post_id' => 5, 'entity_id' => 3, 'status' => 'Pending'],
            ['post_id' => 8, 'entity_id' => 6, 'status' => 'Approved'],
        ]);
        $path = '/test-post-archive?entity_id=3&also_owned_by=6,11&category=news&sort=title&limit=2';
        $this->getJson($path)->assertOk()->assertJsonPath('data.total', 4)
            ->assertJsonPath('data.data.0.id', 1)->assertJsonPath('data.data.1.id', 2);
        $this->getJson($path.'&page=2')->assertOk()->assertJsonPath('data.data.0.id', 3)
            ->assertJsonPath('data.data.1.id', 4);
        $this->getJson($path.'&ownership=primary')->assertOk()->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.id', 1);
        $this->getJson($path.'&ownership=additional')->assertOk()->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.data.0.id', 2)->assertJsonPath('data.data.1.id', 3);
        $this->getJson('/test-post-archive?entity_id=3&ownership=additional')->assertJsonPath('data.total', 0);
        $this->getJson($path.'&ownership=invalid')->assertUnprocessable();
        $faculty = $path.'&faculty_feed=1';
        $this->getJson($faculty)->assertOk()->assertJsonPath('data.total', 3)
            ->assertJsonPath('data.data.0.id', 1)->assertJsonPath('data.data.1.id', 2);
        $this->getJson($faculty.'&ownership=additional')->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.id', 2);
        DB::table('posts')->where('id', 3)->update(['category' => 'Notice']);
        DB::table('post_tagged_entities')->insert(['post_id' => 3, 'entity_id' => 3, 'status' => 'Pending']);
        $combined = '/test-post-archive?entity_id=3&also_owned_by=6,11&faculty_feed=1&ownership=additional';
        $this->getJson($combined)->assertJsonPath('data.total', 1);
        DB::table('post_tagged_entities')->where('post_id', 3)->update(['status' => 'Approved']);
        $this->getJson($combined)->assertJsonPath('data.total', 2);
        DB::table('post_tagged_entities')->where('post_id', 3)->delete();
        foreach (['research', 'event'] as $category) {
            DB::table('posts')->where('id', 3)->update(['category' => $category]);
            $this->getJson($combined)->assertJsonPath('data.total', 2);
        }
        $this->getJson('/test-post-archive?entity_id=3')->assertJsonPath('data.total', 3);
        $this->getJson('/test-post-archive?entity_id=3&also_owned_by=6,abc')->assertUnprocessable();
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

    public function test_protected_attachments_require_published_parent_and_deletion_is_post_scoped(): void
    {
        $disk = \Illuminate\Support\Facades\Storage::fake('local');
        foreach ([1, 2] as $id) {
            DB::table('posts')->insert(['id'=>$id, 'owner_entity_id'=>$id, 'post_status'=>'Draft',
                'post_title'=>'Announcement', 'post_excerpt'=>'Excerpt', 'category'=>'notice', 'published_at'=>now()->subDay()]);
            $disk->put("protected-posts/$id.pdf", 'sample');
            DB::table('post_attachments')->insert(['id'=>$id,'post_id'=>$id,'public_key'=>"doc$id",
                'mime_type'=>'application/pdf', 'file_name'=>'notice.pdf','sort_order'=>0,'file_size'=>6,
                'attachment_uri'=>"protected-posts/$id.pdf"]);
        }
        $url = \App\Models\PostAttachment::findOrFail(1)->url;
        $this->get($url)->assertNotFound();
        DB::table('posts')->where('id',1)->update(['post_status'=>'Published']);
        $this->get($url)->assertOk()->assertHeader('X-Content-Type-Options','nosniff');
        $deleted = app(\App\Services\PostAttachmentService::class)->deleteAttachments(\App\Models\Post::findOrFail(1), [1,2]);
        $this->assertSame(1, $deleted);
        $disk->assertExists('protected-posts/2.pdf');
        $this->get($url)->assertNotFound();
    }

    public function test_upload_requires_matching_approved_extension(): void
    {
        $file = \Illuminate\Http\UploadedFile::fake()->create('notice.pdf',1,'application/pdf');
        $this->assertSame('pdf', \App\Support\WebsiteUpload::extension($file));
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        \App\Support\WebsiteUpload::extension(\Illuminate\Http\UploadedFile::fake()->create('notice.txt',1,'application/pdf'));
    }
}
