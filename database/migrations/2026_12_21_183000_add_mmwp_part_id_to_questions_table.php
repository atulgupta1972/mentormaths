<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('questions', function (Blueprint $table) {
            $table->foreignId('mmwp_part_id')
                ->nullable()
                ->after('syllabus_topic_id')
                ->constrained('mmwp_parts')
                ->nullOnDelete();
            $table->unique('mmwp_part_id');
        });
    }

    public function down(): void
    {
        Schema::table('questions', function (Blueprint $table) {
            $table->dropUnique(['mmwp_part_id']);
            $table->dropConstrainedForeignId('mmwp_part_id');
        });
    }
};
