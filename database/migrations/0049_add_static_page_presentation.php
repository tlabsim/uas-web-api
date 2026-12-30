<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('entity_static_pages', function (Blueprint $table) {
            $table->string('editor_mode', 16)->default('primary');
            $table->string('page_layout', 16)->default('default');
        });
    }

    public function down(): void
    {
        Schema::table('entity_static_pages', function (Blueprint $table) {
            $table->dropColumn(['editor_mode', 'page_layout']);
        });
    }
};
