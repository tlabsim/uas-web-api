<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE personnels_cache
                MODIFY sex ENUM('Male','Female','Other') NULL,
                MODIFY personnel_type ENUM('Teacher','Teaching Staff','Executive','Officer','Staff','Associate','Other') NOT NULL");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            if (DB::table('personnels_cache')->whereNull('sex')->orWhere('personnel_type','Teaching Staff')->exists()) {
                throw new RuntimeException('Invalidate incompatible cache rows before reverting.');
            }
            DB::statement("ALTER TABLE personnels_cache
                MODIFY sex ENUM('Male','Female','Other') NOT NULL,
                MODIFY personnel_type ENUM('Teacher','Executive','Officer','Staff','Associate','Other') NOT NULL");
        }
    }
};
