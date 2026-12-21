<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mmwp_cases', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 120)->unique();
            $table->foreignId('grade_level_id')->nullable()->constrained('grade_levels')->nullOnDelete();
            $table->foreignId('syllabus_chapter_id')->nullable()->constrained('syllabus_chapters')->nullOnDelete();
            $table->string('class_label', 40)->nullable();
            $table->string('chapter_label', 120)->nullable();
            $table->string('topic', 120)->nullable();
            $table->string('title', 160);
            $table->text('stem');
            $table->string('difficulty', 20)->default('Medium');
            $table->string('status', 20)->default('published');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'grade_level_id', 'sort_order']);
        });

        Schema::create('mmwp_parts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mmwp_case_id')->constrained('mmwp_cases')->cascadeOnDelete();
            $table->string('part_label', 20);
            $table->text('question_text');
            $table->string('answer_format', 20)->default('integer');
            $table->string('correct_answer', 120);
            $table->unsignedTinyInteger('decimal_places')->nullable();
            $table->text('method_hint')->nullable();
            $table->text('explanation')->nullable();
            $table->unsignedTinyInteger('marks')->default(1);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['mmwp_case_id', 'sort_order']);
        });

        Schema::create('student_mmwp_progress', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('mmwp_case_id')->constrained('mmwp_cases')->cascadeOnDelete();
            $table->json('answers')->nullable();
            $table->json('part_results')->nullable();
            $table->string('status', 20)->default('in_progress');
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'mmwp_case_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_mmwp_progress');
        Schema::dropIfExists('mmwp_parts');
        Schema::dropIfExists('mmwp_cases');
    }
};
