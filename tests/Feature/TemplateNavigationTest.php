<?php

namespace Tests\Feature;

use App\Http\Controllers\Editor\MenuController;
use App\Models\EntityPageCategory;
use App\Models\EntityStaticPage;
use App\Models\EntityWebSetting;
use App\Services\EntityNavigationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class TemplateNavigationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        Schema::disableForeignKeyConstraints();
        foreach (glob(database_path('migrations/000[1-6]_*.php')) as $migration) {
            (require $migration)->up();
        }
        DB::table('entity_profiles')->insert(['entity_id' => 9, 'slug' => 'society']);
        DB::table('entities_cache')->insert([
            'entity_id' => 9, 'entity_type' => 'Student Club', 'entity_category' => 'Association',
            'name' => 'Test Society', 'name_bn' => 'Society',
        ]);
    }

    private function editor(array $params = []): Request
    {
        $request = Request::create('/', 'GET', $params + ['entity_id' => 9, 'include_menu_pages' => 1]);
        $request->attributes->set('current_role_scope', 9);
        return $request;
    }

    private function navigation(): array
    {
        return app(EntityNavigationService::class)->buildForEntity(9)['items'];
    }

    public function test_editor_first_visit_seeds_once_and_page_placement_survives(): void
    {
        $editor = new MenuController();
        $page = EntityStaticPage::create([
            'entity_id' => 9, 'page_title' => 'Membership', 'menu_text' => 'Join Us',
            'page_slug' => 'join', 'page_content' => 'Welcome', 'is_menu' => true,
            'page_status' => 'Published', 'menu_order' => 999,
        ]);
        $page->replicate()->fill(['page_slug' => 'later', 'published_at' => now()->addDay()])->save();
        $this->assertSame(403, $editor->indexCategories($this->editor(['entity_id' => 8]))->status());
        $this->assertSame(0, EntityPageCategory::count());
        $data = $editor->indexCategories($this->editor())->getData(true);
        $this->assertSame(['join'], array_column($data['menu_pages'], 'page_slug'));
        $defaults = ['Home', 'Events', 'Notices', 'Committee', 'News', 'Campus directory'];
        $this->assertSame($defaults, array_column($data['data'], 'menu_text'));
        $this->assertSame([...$defaults, 'Join Us'], array_column($this->navigation(), 'label'));
        $this->assertSame(6, EntityPageCategory::count());
        $this->assertSame(1, EntityWebSetting::count());
        $page->update(['page_category' => $data['data'][1]['id']]);
        $this->assertSame('Join Us', $this->navigation()[1]['children'][0]['label']);
        $this->assertCount(6, $this->navigation());
    }

    public function test_matching_page_only_replaces_a_leaf_while_published(): void
    {
        $editor = new MenuController();
        $links = $editor->indexCategories($this->editor())->getData(true)['template_links'];
        $news = collect($links)->firstWhere('label', 'News');
        $page = EntityStaticPage::create([
            'entity_id' => 9, 'page_title' => 'News', 'page_content' => 'Stories',
            'page_slug' => 'stories', 'page_status' => 'Published', 'is_menu' => true,
        ]);
        $items = collect($this->navigation())->where('label', 'News');
        $this->assertSame(['static_page'], $items->pluck('type')->all());
        $page->update(['page_status' => 'Draft']);
        $this->assertContains('/society/news', array_column($this->navigation(), 'href'));
        $page->update(['page_status' => 'Published', 'page_category' => $news['id']]);
        $parent = collect($this->navigation())->firstWhere('label', 'News');
        $this->assertSame('stories', $parent['children'][0]['page_slug']);
    }

    public function test_curator_edits_survive_reloads_and_appearance_changes(): void
    {
        $this->navigation();
        $editor = new MenuController();
        $rows = $editor->indexCategories($this->editor())->getData(true)['data'];
        $rows[1]['menu_text'] = 'Calendar';
        $rows[2]['is_menu'] = false;
        unset($rows[4]);
        $response = $editor->updateCategoriesAll($this->editor(['categories' => array_reverse($rows)]));
        $this->assertSame(200, $response->status(), $response->getContent());
        $this->assertSame(['Campus directory', 'Committee', 'Calendar', 'Home'], array_column($this->navigation(), 'label'));
        EntityWebSetting::create([
            'entity_id' => 9, 'key_group' => 'Website appearance', 'setting_key' => 'club_home',
            'value' => '{"nav_label":"Leadership"}',
        ]);
        DB::table('entity_profiles')->update(['slug' => 'debate']);
        $this->assertSame(['Campus directory', 'Leadership', 'Calendar', 'Home'], array_column($this->navigation(), 'label'));
        $this->assertSame(['/','/debate#committee','/debate/events','/debate'], array_column($this->navigation(), 'href'));
        $disabled = EntityWebSetting::create([
            'entity_id' => 9, 'key_group' => 'Website appearance', 'setting_key' => 'homepage_sections_disabled',
            'value' => '["committee"]',
        ]);
        $this->assertSame(['Campus directory', 'Calendar', 'Home'], array_column($this->navigation(), 'label'));
        $disabled->delete();
        $this->assertSame(['Campus directory', 'Leadership', 'Calendar', 'Home'], array_column($this->navigation(), 'label'));
    }

    #[TestWith(['Society', 'Association', '/society#committee'])]
    #[TestWith(['Residential Hall', 'Residential', '/society/personnel'])]
    #[TestWith(['Faculty', 'Academic', '/society/research'])]
    #[TestWith(['Department', 'Academic', '/society/faculties'])]
    #[TestWith(['Institute', 'Academic', '/society/academic-calendar'])]
    public function test_site_first_visit_respects_existing_menus(string $type, string $category, string $link): void
    {
        DB::table('entities_cache')->update(['entity_type' => $type, 'entity_category' => $category]);
        EntityPageCategory::create([
            'entity_id' => 9, 'category_name' => 'News', 'category_slug' => 'news', 'menu_text' => 'Our news',
            'is_menu' => true, 'link_url' => '/press',
        ]);
        $links = array_column($this->navigation(), 'href');
        $this->assertContains($link, $links);
        $this->assertSame(in_array($type, ['Department','Institute']), in_array('/society/academic-calendar', $links));
        $this->assertContains('/press', $links);
        $this->assertNotContains('/society/news', $links);
        $this->assertSame($links, array_column((new MenuController())->indexCategories($this->editor())->getData(true)['data'], 'link_url'));
    }
}
