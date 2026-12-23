<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('mmwp_cases') && ! Schema::hasColumn('mmwp_cases', 'test_number')) {
            Schema::table('mmwp_cases', function (Blueprint $table) {
                $table->unsignedSmallInteger('test_number')->default(1);
            });
        }

        if (! Schema::hasColumn('worksheets', 'mmwp_test_number')) {
            Schema::table('worksheets', function (Blueprint $table) {
                $table->unsignedSmallInteger('mmwp_test_number')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('mmwp_cases', 'test_number')) {
            Schema::table('mmwp_cases', fn (Blueprint $table) => $table->dropColumn('test_number'));
        }

        if (Schema::hasColumn('worksheets', 'mmwp_test_number')) {
            Schema::table('worksheets', fn (Blueprint $table) => $table->dropColumn('mmwp_test_number'));
        }
    }
};
