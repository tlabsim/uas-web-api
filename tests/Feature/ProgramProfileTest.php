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

    public function test_calendar_is_scoped_by_program_and_session_not_the_year_label(): void
    {
        config(['ims.ams_internal_url'=>'https://ams.test/internal', 'ims.ams_calendar_token'=>'web-test',
            'ims.ams_public_url'=>'https://ams.test']);
        $program = fn ($id) => ['id'=>$id, 'title'=>'Program '.$id, 'sessions'=>[
            ['id'=>$id+10, 'program_id'=>$id, 'session'=>'2025-26', 'start_date'=>'2025-07-01',
                'end_date'=>null, 'number_of_terms'=>4],
        ]];
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Http::fake([
            'ams.test/internal/entities/6/academic-calendar'=>\Illuminate\Support\Facades\Http::response(['data'=>[
                'entity_id'=>6,'programs'=>[$program(1),$program(2),$program(3)],
            ]]),
            'ams.test/sessions/12/calendar'=>\Illuminate\Support\Facades\Http::response(['data'=>[
                'session_id'=>12, 'terms'=>[['id'=>4,'number'=>2,'name'=>'Second',
                    'start'=>now('Asia/Dhaka')->toDateString(), 'end'=>now('Asia/Dhaka')->addDay()->toDateString(),
                    'class_start'=>'2026-02-12','events'=>[
                    ['title'=>'Registration','remarks'=>'Staff note'],
                ]]],
            ]]),
        ]);
        EntityProgramProfile::create(['entity_id'=>6,'ims_program_id'=>3,'status'=>'Published','is_visible'=>false]);
        $url = '/api/entity/academic-calendar?entity_id=6';
        $this->getJson($url.'&program=1&session=12')->assertNotFound();
        $this->getJson($url.'&program=3')->assertNotFound();
        $this->getJson($url.'&program=2&session=12')->assertOk()
            ->assertJsonCount(2,'data.programs')->assertJsonPath('data.session.id',12)
            ->assertJsonPath('data.session.current_term',2)->assertJsonPath('data.session.class_start_date',null)
            ->assertJsonPath('data.terms.0.events.0.title','Registration')->assertDontSee('Staff note');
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
