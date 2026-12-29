<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('post_translations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('post_id')->constrained()->cascadeOnDelete();
            $table->char('source_hash', 64);
            $table->string('source_language', 12);
            $table->string('language', 12);
            $table->text('title');
            $table->mediumText('content');
            $table->text('excerpt')->nullable();
            $table->string('reviewed_by')->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
            $table->unique(['post_id', 'source_hash', 'language']);
        });

        Schema::create('post_translation_suggestions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('translation_id')->constrained('post_translations')->cascadeOnDelete();
            $table->text('suggestion');
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('post_translation_suggestions');
        Schema::dropIfExists('post_translations');
    }
};
