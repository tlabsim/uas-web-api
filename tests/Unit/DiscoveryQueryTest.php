<?php

namespace Tests\Unit;

use App\Support\DiscoveryQuery;
use PHPUnit\Framework\TestCase;

class DiscoveryQueryTest extends TestCase
{
    public function test_terms_preserve_department_and_degree_intent(): void
    {
        $query = new DiscoveryQuery('B.Sc. in CSTE');
        $this->assertSame(['bsc', 'cste'], array_keys($query->terms));
        $this->assertContains('bachelor', $query->terms['bsc']);
        $this->assertContains('faculty', (new DiscoveryQuery('teachers'))->terms['teachers']);
        $this->assertContains('admission', (new DiscoveryQuery('ভর্তি'))->terms['ভর্তি']);
        $this->assertSame([], (new DiscoveryQuery('_%'))->terms);
    }

    public function test_correction_is_bounded_and_can_use_local_names(): void
    {
        $query = new DiscoveryQuery('CSTE admisson');
        $query->learn('CSTE');
        $this->assertSame('cste admission', $query->correction());
        $query = new DiscoveryQuery('ashadn');
        $this->assertNull($query->correction());
        $query->learn('Dr. Ashadun Nobi');
        $this->assertSame('ashadun', $query->correction());
    }
}
