<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PublicationDirectoryTest extends TestCase
{
    public function test_directory_lists_public_profile_work_once_and_filters_before_pagination(): void
    {
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        foreach (['0007', '0008', '0019', '0020', '0021'] as $prefix) {
            (require glob(database_path("migrations/{$prefix}_*.php"))[0])->up();
        }
        foreach ([1, 2, 3] as $id) {
            DB::table('personnel_profiles')->insert(['personnel_id' => "person$id", 'researcher_id' => $id]);
        }
        DB::table('personnels_cache')->insert([
            'personnel_id' => 'person3', 'personnel_type' => 'Staff', 'first_name' => 'Test',
            'first_name_bn' => 'Test', 'sex' => 'Other', 'designation' => 'Staff',
        ]);
        foreach (range(1, 19) as $id) {
            DB::table('publications')->insert([
                'id' => $id, 'title' => "Study $id", 'type' => 'Journal Article', 'link_url' => '',
                'publication_date' => '2024-01-01', 'deleted_at' => $id === 18 ? now() : null,
            ]);
            DB::table('publication_authors')->insert([
                'publication_id' => $id, 'internal_author_id' => $id === 19 ? 3 : 1,
                'author_name' => 'First', 'sl' => 1, 'show_in_profile' => $id !== 17,
            ]);
        }
        DB::table('publication_authors')->insert([
            'publication_id' => 16, 'internal_author_id' => 2, 'author_name' => 'Second', 'sl' => 2, 'show_in_profile' => true,
        ]);
        DB::table('publication_meta')->insert(['publication_id' => 16, 'meta_key' => 'journal', 'meta_value' => 'Ecology']);
        $this->getJson('/api/publications')->assertOk()->assertJsonPath('data.total', 16)
            ->assertJsonCount(15, 'data.items')->assertJsonPath('data.items.0.title', 'Study 16')
            ->assertJsonPath('data.items.0.authors.1.profile', 'person2');
        $this->getJson('/api/publications?page=2')->assertJsonCount(1, 'data.items');
        $this->getJson('/api/publications?q=Ecology&year=2024&type=Journal%20Article')->assertJsonPath('data.total', 1);
        $this->getJson('/api/publications?q=Second')->assertJsonPath('data.total', 1);
        $this->getJson('/api/publications?year=2023')->assertJsonPath('data.total', 0);
    }
}
