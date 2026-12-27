<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('entity_program_profiles', function (Blueprint $table) {
            $table->json('presentation')->nullable();
            $table->json('faqs')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('entity_program_profiles', function (Blueprint $table) {
            $table->dropColumn(['presentation', 'faqs']);
        });
    }
};
