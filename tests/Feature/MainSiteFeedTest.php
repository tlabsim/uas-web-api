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
        config(['ims.api_base_url'=>'https://ims.test','ims.university_id'=>1]);
        $unit=fn ($id,$parent,$type,$active=true)=>[
            'id'=>$id,'parent_entity'=>$parent,'type'=>['name'=>$type],'name'=>'Unit '.$id,
            'is_active'=>$active,'internal_notes'=>'private',
        ];
        Http::preventStrayRequests();
        Http::fake([
            'ims.test/entities/3/programs*'=>Http::response(['data'=>[
                ['academic_unit_id'=>3,'status'=>'Active','level'=>['name'=>'Master']],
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
        $this->assertArrayNotHasKey('internal_notes',$units[2]);
    }
}
