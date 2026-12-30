<?php

namespace Tests\Feature;

use App\Http\Controllers\Editor\PageController;
use App\Http\Controllers\PageController as PublicPages;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class StaticPagePresentationTest extends TestCase
{
    public function test_page_settings_and_raw_source_round_trip(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        Schema::disableForeignKeyConstraints();
        (require database_path('migrations/0006_create_entity_static_pages_table.php'))->up();
        (require database_path('migrations/0049_add_static_page_presentation.php'))->up();
        $editor = new PageController();
        $request = Request::create('/', 'POST', [
            'page_title' => 'Design', 'page_slug' => 'design', 'page_status' => 'Published',
            'page_content' => '<!doctype html><html><body>Example</body></html>',
            'editor_mode' => 'html', 'page_layout' => 'canvas', 'is_menu' => true,
        ]);
        $request->attributes->set('current_role_scope', 8);
        $id = $editor->store($request)->getData(true)['data']['id'];
        $request->merge(['page_layout' => 'full']);
        $editor->update($request, $id);
        $page = (new PublicPages())->show(Request::create('/', 'GET', [
            'entity_id' => 8, 'page_slug' => 'design',
        ]))->getData(true)['data'];
        $this->assertSame('full', $page['page_layout']);
        $this->assertSame('html', $page['editor_mode']);
        $this->assertSame($request->page_content, $page['page_content']);
        $this->assertTrue($page['is_menu']);
        $this->expectException(ValidationException::class);
        $editor->update($request->merge(['page_layout' => 'unknown']), $id);
    }
}
