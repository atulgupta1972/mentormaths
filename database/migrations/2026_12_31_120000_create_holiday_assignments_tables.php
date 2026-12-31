<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('holiday_assignments', function (Blueprint $table) {
            $table->id();
            $table->string('code', 32)->unique();
            $table->string('title')->nullable();
            $table->foreignId('academic_year_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('grade_level_id')->constrained()->cascadeOnDelete();
            $table->foreignId('board_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('syllabus_chapter_id')->nullable()->constrained()->nullOnDelete();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('announced_at')->nullable();
            $table->timestamps();
        });

        Schema::create('holiday_assignment_worksheets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('holiday_assignment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('worksheet_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->unique(['holiday_assignment_id', 'worksheet_id'], 'ha_worksheet_unique');
        });

        Schema::create('holiday_assignment_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('holiday_assignment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_enrollment_id')->constrained()->cascadeOnDelete();
            $table->date('due_date');
            $table->timestamp('announced_at')->nullable();
            $table->timestamp('last_reminder_at')->nullable();
            $table->timestamps();
            $table->unique(['holiday_assignment_id', 'student_enrollment_id'], 'ha_recipient_unique');
        });

        Schema::create('holiday_assignment_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('holiday_assignment_recipient_id')
                ->constrained('holiday_assignment_recipients')
                ->cascadeOnDelete();
            $table->foreignId('worksheet_id')->constrained()->cascadeOnDelete();
            $table->foreignId('set_assignment_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['holiday_assignment_recipient_id', 'worksheet_id'], 'ha_link_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('holiday_assignment_links');
        Schema::dropIfExists('holiday_assignment_recipients');
        Schema::dropIfExists('holiday_assignment_worksheets');
        Schema::dropIfExists('holiday_assignments');
    }
};