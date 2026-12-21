<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mmwp_cases', function (Blueprint $table) {
            $table->string('slug', 180)->change();
            $table->string('chapter_label', 255)->nullable()->change();
            $table->string('topic', 255)->nullable()->change();
            $table->string('title', 255)->change();
        });

        Schema::table('mmwp_parts', function (Blueprint $table) {
            $table->string('part_label', 40)->change();
            $table->string('correct_answer', 255)->change();
        });
    }

    public function down(): void
    {
        Schema::table('mmwp_cases', function (Blueprint $table) {
            $table->string('slug', 120)->change();
            $table->string('chapter_label', 120)->nullable()->change();
            $table->string('topic', 120)->nullable()->change();
            $table->string('title', 160)->change();
        });

        Schema::table('mmwp_parts', function (Blueprint $table) {
            $table->string('part_label', 20)->change();
            $table->string('correct_answer', 120)->change();
        });
    }
};
