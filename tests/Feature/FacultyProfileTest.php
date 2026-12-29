<?php

namespace Tests\Feature;

use App\Http\Controllers\Entity\ProfileController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FacultyProfileTest extends TestCase
{
    public function test_new_entity_is_not_created_by_preview_and_can_be_saved_with_its_ims_id(): void
    {
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        (require database_path('migrations/0001_create_entity_profiles_table.php'))->up();
        (require database_path('migrations/0047_add_directory_card_image_to_entity_profiles.php'))->up();
        config(['ims.api_base_url' => 'https://ims.test']);
        Http::fake(['ims.test/entities/3' => Http::response(['data' => [
            'id' => 3, 'short_name' => 'FENG', 'full_name' => 'Faculty of Engineering',
            'type' => ['name' => 'Faculty'],
        ]])]);
        $controller = app(ProfileController::class);
        $data = $controller->show(Request::create('/', 'GET', ['entity_id' => 3]))->getData(true);
        $this->assertSame('feng', $data['data']['slug']);
        $this->assertTrue($data['data']['is_new']);
        $this->assertSame('Faculty', $data['data']['entity_type']);
        $this->assertDatabaseCount('entity_profiles', 0);
        $result = $controller->update(Request::create('/', 'PUT', [
            'entity_id' => 3, 'slug' => 'feng', 'entity_introduction' => 'Introduction',
        ]));
        $this->assertSame(200, $result->status());
        $this->assertDatabaseHas('entity_profiles', ['entity_id' => 3, 'slug' => 'feng']);
        $stale = $controller->update(Request::create('/', 'PUT', [
            'entity_id' => 3, 'slug' => 'other', 'create_only' => true,
        ]));
        $this->assertSame(409, $stale->status());
        $this->assertDatabaseHas('entity_profiles', ['entity_id' => 3, 'slug' => 'feng', 'entity_introduction' => 'Introduction']);
        $update = fn ($fields) => $controller->update(Request::create('/', 'PUT', $fields + ['entity_id' => 3, 'slug' => 'feng']));
        $url = 'https://media.test/card.webp';
        $this->assertSame(422, $update(['directory_card_image_url' => 'data:text/plain,not-an-image'])->status());
        $this->assertSame(200, $update(['directory_card_image_url' => $url])->status());
        $update(['entity_introduction' => 'Updated']);
        $this->assertDatabaseHas('entity_profiles', ['entity_id' => 3, 'directory_card_image_url' => $url]);
        $this->assertSame(200, $update(['directory_card_image_url' => null])->status());
        $this->assertDatabaseHas('entity_profiles', ['entity_id' => 3, 'directory_card_image_url' => null]);
    }
}
