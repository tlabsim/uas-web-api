<?php

namespace Tests\Feature;

use App\Services\MainSiteFeed;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MainSiteFeedTest extends TestCase
{
    public function test_feed_includes_only_public_active_descendants_and_their_own_degrees(): void
    {
        $this->assertSame(':memory:',config('database.connections.sqlite.database'));
        (require database_path('migrations/0001_create_entity_profiles_table.php'))->up();
        (require database_path('migrations/0045_create_entity_program_profiles_table.php'))->up();
        config(['ims.api_base_url'=>'https://ims.test','ims.university_id'=>1]);
        config(['ims.ams_internal_url'=>'https://ams.test/internal','ims.ams_calendar_token'=>'web-test']);
        $unit=fn ($id,$parent,$type,$active=true)=>[
            'id'=>$id,'parent_entity'=>$parent,'type'=>['name'=>$type],'name'=>'Unit '.$id,
            'is_active'=>$active,'internal_notes'=>'private',
        ];
        Http::preventStrayRequests();
        Http::fake([
            'ams.test/internal/entities/3/academic-calendar'=>Http::response(['data'=>[
                'entity_id'=>3,'programs'=>[['id'=>71,'sessions'=>[
                        ['program_id'=>71,'id'=>205,'session'=>'2024-25','notes'=>'private'],
                        ['program_id'=>72,'id'=>206,'session'=>'2025-26'],
                ]]],
            ]]),
            'ims.test/entities/3/programs*'=>Http::response(['data'=>[
                ['id'=>71,'academic_unit_id'=>3,'status'=>'Active','level'=>['name'=>'Master'],
                    'full_program_title'=>'Computing','credit_requirements'=>42,'internal_notes'=>'private'],
                ['academic_unit_id'=>4,'status'=>'Active','level'=>['name'=>'PhD']],
                ['academic_unit_id'=>3,'status'=>'Inactive','level'=>['name'=>'Diploma']],
            ]]),
            'ims.test/entities*'=>Http::response(['data'=>[
                $unit(1,null,'University'),$unit(2,1,'Faculty'),$unit(3,2,'Department'),
                $unit(4,1,'Faculty',false),$unit(5,4,'Department'),$unit(6,null,'University'),
            ]]),
        ]);
        $feed=app(MainSiteFeed::class);
        $this->assertSame(1,$feed->refreshPrograms());
        $units=$feed->data()['units'];
        $this->assertSame([1,2,3],array_column($units,'id'));
        $this->assertSame(['Master'],$units[2]['levels']);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/entities/3/programs?') && !isset($r['include_calendar_sessions']));
        Http::assertSent(fn ($r) => $r->url() === 'https://ams.test/internal/entities/3/academic-calendar'
            && $r->hasHeader('Authorization', 'Bearer web-test'));
        $this->assertSame([['id'=>71,'title'=>'Computing','level'=>'Master','years'=>null,'credits'=>42,
            'sessions'=>[['id'=>205,'session'=>'2024-25','batch_name'=>null]]]],$units[2]['programs']);
        $this->assertArrayNotHasKey('internal_notes',$units[2]);
    }
}
