<?php

namespace Tests\Feature;

use App\Http\Controllers\Entity\ProfileController;
use App\Http\Controllers\EntityController;
use App\Models\EntityCache;
use App\Models\EntityWebSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class HallStatsTest extends TestCase
{
    public function test_hall_stats_are_optional_scoped_and_preserve_zero(): void
    {
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        (require database_path('migrations/0001_create_entity_profiles_table.php'))->up();
        (require database_path('migrations/0002_create_entities_cache_table.php'))->up();
        (require database_path('migrations/0047_add_directory_card_image_to_entity_profiles.php'))->up();
        (require database_path('migrations/0003_create_entity_web_settings_table.php'))->up();
        config(['ims.api_base_url' => 'https://ims.test']);
        Http::preventStrayRequests();
        Http::fake(['ims.test/entities/10' => Http::response(['data' => [
            'id' => 10, 'type' => ['name' => 'Residential Hall'],
        ]])]);
        $controller = app(ProfileController::class);
        $update = fn ($fields) => $controller->update(Request::create('/', 'PUT', $fields + ['entity_id' => 10, 'slug' => 'ash']));
        $read = fn () => $controller->show(Request::create('/', 'GET', ['entity_id' => 10]))->getData(true)['data'];
        $this->assertSame(200, $update(['hall_stats' => [
            'rooms' => '100', 'foreign_students' => '0', 'gender' => 'Male', 'establishment_year' => '2016',
            'residential_students' => null,
        ]])->status());
        $cache = EntityCache::create(['entity_id' => 10, 'entity_type' => 'Hall', 'entity_category' => 'Residential',
            'name' => 'Test Hall', 'name_bn' => '']);
        $update(['entity_introduction' => 'Welcome']);
        $this->assertEquals(['rooms' => 100, 'foreign_students' => 0, 'gender' => 'Male', 'establishment_year' => 2016], $read()['hall_stats']);
        $this->assertSame(0, $read()['hall_stats']['foreign_students']);
        $key = ['entity_id' => 10, 'key_group' => 'Entity profile', 'setting_key' => 'hall_stats'];
        $this->assertDatabaseHas('entity_web_settings', $key + ['value_type' => 'json']);
        $settings = app(EntityController::class)->settings(Request::create('/', 'GET', ['entity_id' => 10]))->getData(true);
        $this->assertSame($read()['hall_stats'], json_decode($settings['data']['Entity profile']['hall_stats'], true));
        $update(['hall_stats' => ['rooms' => 50]]);
        $this->assertDatabaseCount('entity_web_settings', 1);
        $this->assertSame(['rooms' => 50], $read()['hall_stats']);
        $other = ['entity_id' => 10, 'key_group' => 'Website appearance', 'setting_key' => 'accent', 'value' => '#096756'];
        EntityWebSetting::create($other);
        foreach ([['rooms' => -1], ['foreign_students' => 1.5], ['unknown' => 42], ['gender' => 'invalid']] as $invalid) {
            $this->assertSame(422, $update(['hall_stats' => $invalid])->status());
        }
        $saved = $update(['establishment_date' => '2015-01-01', 'hall_stats' => ['establishment_year' => 2016, 'rooms' => null]]);
        $this->assertSame('2015-01-01', $saved->getData(true)['data']['establishment_date']);
        $this->assertSame('2015-01-01', $read()['establishment_date']);
        $this->assertNull($read()['hall_stats']);
        $this->assertDatabaseMissing('entity_web_settings', $key);
        $this->assertDatabaseHas('entity_web_settings', $other);
        $cache->update(['entity_type' => 'Department']);
        $this->assertSame(422, $update(['hall_stats' => ['rooms' => 1]])->status());
    }
}
