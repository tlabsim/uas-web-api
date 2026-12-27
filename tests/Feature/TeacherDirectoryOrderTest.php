<?php

namespace Tests\Feature;

use App\Http\Controllers\TeacherController;
use App\Services\ImsTeacherCacheService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TeacherDirectoryOrderTest extends TestCase
{
    public function test_seniority_precedes_affiliation_and_unranked_teachers_come_last(): void
    {
        Schema::create('entity_profiles', function (Blueprint $table) {
            $table->integer('entity_id')->primary();
        });
        DB::table('entity_profiles')->insert(['entity_id' => 6]);
        Schema::create('personnels_cache', function (Blueprint $table) {
            $table->string('personnel_id')->primary();
            $table->integer('seniority_order')->nullable();
            foreach (['personnel_type', 'title', 'first_name', 'last_name', 'designation', 'photo_url',
                'institutional_mail', 'primary_phone', 'primary_affiliation_name',
                'primary_affiliation_entity_id', 'primary_affiliation_type'] as $field) {
                $table->string($field)->nullable();
            }
        });
        Schema::create('personnel_affiliations_cache', function (Blueprint $table) {
            $table->integer('source_affiliation_id')->primary();
            $table->string('personnel_id');
            $table->integer('entity_id');
            $table->string('entity_name')->nullable();
            $table->string('affiliation_type')->nullable();
            $table->boolean('is_primary');
            $table->boolean('is_active');
        });
        foreach ([[1, 1, false], [2, 10, true], [3, null, true], [4, 0, false]] as [$id, $rank, $primary]) {
            DB::table('personnels_cache')->insert(['personnel_id' => (string) $id,
                'personnel_type' => 'Teacher', 'first_name' => 'Teacher ' . $id, 'seniority_order' => $rank]);
            DB::table('personnel_affiliations_cache')->insert(['source_affiliation_id' => $id,
                'personnel_id' => (string) $id, 'entity_id' => 6, 'is_primary' => $primary, 'is_active' => true]);
        }
        $this->mock(ImsTeacherCacheService::class, function ($mock) {
            $mock->shouldReceive('syncEntityTeachersIfStale')->once()->with(6)->andReturn([]);
        });
        $response = app(TeacherController::class)->index(Request::create('/api/teachers', 'GET', ['entity_id' => 6]));
        $data = $response->getData(true)['data'];
        $this->assertSame(['4', '1', '2', '3'], array_column($data, 'personnel_id'));
        $this->assertSame([0, 1, 10, null], array_column($data, 'seniority_order'));
    }
}
