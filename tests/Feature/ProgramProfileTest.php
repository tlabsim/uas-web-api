<?php

namespace Tests\Feature;

use App\Http\Controllers\Editor\ProgramProfileController;
use App\Models\EntityProgramProfile;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ProgramProfileTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('entity_profiles', function (Blueprint $table) {
            $table->unsignedBigInteger('entity_id')->primary();
            $table->string('slug')->nullable();
        });
        Schema::create('media_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('owner_entity_id');
            $table->string('media_type');
            $table->softDeletes();
        });
        (require database_path('migrations/0045_create_entity_program_profiles_table.php'))->up();
        (require database_path('migrations/0046_add_program_presentation_options.php'))->up();
        DB::table('entity_profiles')->insert([['entity_id' => 6], ['entity_id' => 7]]);

        Route::put('/test-program/{programId}', function (Request $request, int $programId) {
            $request->attributes->set('current_role_scope', 6);
            return app(ProgramProfileController::class)->upsert($request, $programId);
        });
    }

    public function test_it_saves_layout_faqs_and_rich_content_without_changing_another_entity(): void
    {
        EntityProgramProfile::create(['entity_id' => 7, 'ims_program_id' => 1, 'display_title' => 'Other entity']);
        $payload = [
            'status' => 'Published', 'is_visible' => true, 'is_featured' => false, 'sort_order' => 2,
            'overview' => '<p>Overview</p>', 'curriculum' => '<table><tr><td>Course</td></tr></table>',
            'presentation' => ['hero_layout' => 'wide', 'content_layout' => 'tabs', 'show_navigation' => true, 'section_order' => ['curriculum', 'overview']],
            'faqs' => [['question' => 'How to apply?', 'answer' => 'Apply online.']],
        ];
        $this->putJson('/test-program/1', $payload)->assertOk()->assertJsonPath('data.presentation.hero_layout', 'wide')->assertJsonPath('data.faqs.0.answer', 'Apply online.');
        $this->assertSame('Other entity', EntityProgramProfile::where('entity_id', 7)->first()->display_title);
        $this->assertSame($payload['curriculum'], EntityProgramProfile::where('entity_id', 6)->first()->curriculum);
    }

    public function test_public_reads_do_not_leak_drafts_or_hidden_content(): void
    {
        EntityProgramProfile::create(['entity_id' => 6, 'ims_program_id' => 1, 'status' => 'Draft', 'overview' => 'PRIVATE DRAFT']);
        EntityProgramProfile::create(['entity_id' => 6, 'ims_program_id' => 2, 'status' => 'Published', 'is_visible' => false, 'overview' => 'PRIVATE HIDDEN']);
        $response = $this->getJson('/api/entity/program-profiles?entity_id=6')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.is_visible', false);
        $this->assertStringNotContainsString('PRIVATE', $response->getContent());
    }

    public function test_signed_program_preview_reads_drafts_without_publishing_them(): void
    {
        config(['content_preview.secret' => 'test-preview-secret']);
        DB::table('entity_profiles')->where('entity_id', 6)->update(['slug' => 'cste']);
        EntityProgramProfile::create(['entity_id' => 6, 'ims_program_id' => 1, 'status' => 'Draft', 'overview' => '<p>Saved draft content</p>']);
        $expires = now()->addMinutes(5)->timestamp;
        $query = ['entity_slug' => 'cste', 'program_id' => 1, 'expires' => $expires,
            'signature' => \App\Support\ContentPreviewSignature::make('program:cste', 1, $expires)];
        $this->getJson('/api/preview/program?' . http_build_query($query))
            ->assertOk()->assertJsonPath('data.overview', '<p>Saved draft content</p>')->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson('/api/entity/program-profiles?entity_id=6')->assertJsonCount(0, 'data');
        $query['signature'] = \App\Support\ContentPreviewSignature::make('cste', 1, $expires);
        $this->getJson('/api/preview/program?' . http_build_query($query))->assertForbidden();
    }

    public function test_it_rejects_invalid_layouts_and_media_owned_by_another_entity(): void
    {
        $payload = ['status' => 'Published', 'is_visible' => true, 'is_featured' => false, 'sort_order' => 0];
        $this->putJson('/test-program/1', $payload + ['presentation' => ['hero_layout' => 'invalid']])->assertUnprocessable();
        DB::table('media_items')->insert(['id' => 12, 'owner_entity_id' => 7, 'media_type' => 'image']);
        $this->putJson('/test-program/1', $payload + ['hero_media_item_id' => 12])->assertUnprocessable();
    }
}
