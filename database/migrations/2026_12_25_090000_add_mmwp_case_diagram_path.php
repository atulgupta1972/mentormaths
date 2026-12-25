<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('mmwp_cases') && ! Schema::hasColumn('mmwp_cases', 'diagram_path')) {
            Schema::table('mmwp_cases', function (Blueprint $table) {
                $table->string('diagram_path')->nullable()->after('stem');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('mmwp_cases', 'diagram_path')) {
            Schema::table('mmwp_cases', function (Blueprint $table) {
                $table->dropColumn('diagram_path');
            });
        }
    }
};
