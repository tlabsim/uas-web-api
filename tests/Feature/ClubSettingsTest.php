<?php

namespace Tests\Feature;

use App\Http\Controllers\EntityController;
use App\Models\EntityWebSetting;
use Illuminate\Http\Request;
use Tests\TestCase;

class ClubSettingsTest extends TestCase
{
    public function test_hidden_sections_and_expired_committees_only_remain_in_editor_storage(): void
    {
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        (require database_path('migrations/0001_create_entity_profiles_table.php'))->up();
        (require database_path('migrations/0003_create_entity_web_settings_table.php'))->up();
        \Illuminate\Support\Facades\DB::table('entity_profiles')->insert(['entity_id' => 8, 'slug' => 'club']);
        $base = ['entity_id' => 8, 'key_group' => 'Website appearance'];
        $home = EntityWebSetting::create($base + ['setting_key' => 'club_home', 'value_type' => 'json',
            'value' => json_encode(['members' => [['name' => 'Sam']], 'until' => now('Asia/Dhaka')->toDateString(),
                'custom' => ['custom_1' => ['body' => 'Hidden'], 'custom_2' => ['body' => 'Public']]])]);
        $disabled = EntityWebSetting::create($base + ['setting_key' => 'homepage_sections_disabled',
            'value_type' => 'string', 'value' => '["committee","custom_1"]']);
        $read = fn () => json_decode(app(EntityController::class)->settings(Request::create('/', 'GET', ['entity_id' => 8]))
            ->getData(true)['data']['Website appearance']['club_home'], true);
        $this->assertSame(['custom' => ['custom_2' => ['body' => 'Public']]], $read());
        $disabled->update(['value' => '[]']);
        $this->assertSame('Sam', $read()['members'][0]['name']);
        $this->travel(1)->day();
        $this->assertArrayNotHasKey('members', $read());
        $this->assertStringContainsString('Sam', $home->refresh()->value);
    }
}
