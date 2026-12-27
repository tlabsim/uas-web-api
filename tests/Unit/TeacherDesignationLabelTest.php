<?php

namespace Tests\Unit;

use App\Services\ImsTeacherCacheService;
use Tests\TestCase;

class TeacherDesignationLabelTest extends TestCase
{
    public function test_directory_uses_ims_display_label_without_losing_legacy_fallback(): void
    {
        $service = new class extends ImsTeacherCacheService {
            public function label(array $teacher): string
            {
                return $this->resolveDesignation($teacher);
            }
        };

        $this->assertSame('Professor', $service->label(['designation' => [
            'display_label' => 'Professor', 'designation_with_grade' => 'Professor (Grade 3)',
        ]]));
        $this->assertSame('Professor (Grade 2)', $service->label(['designation' => [
            'display_label' => 'Professor (Grade 2)', 'designation_with_grade' => 'Professor (Grade 2)',
        ]]));
        $this->assertSame('Professor (Grade 3)', $service->label(['designation' => [
            'designation_with_grade' => 'Professor (Grade 3)',
        ]]));
    }
}
