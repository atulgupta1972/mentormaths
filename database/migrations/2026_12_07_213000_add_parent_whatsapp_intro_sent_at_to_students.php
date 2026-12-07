<?php

use App\Support\StudentIdentity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('students')) {
            return;
        }

        Schema::table('students', function (Blueprint $table) {
            if (! Schema::hasColumn('students', 'parent_whatsapp_intro_sent_at')) {
                $table->timestamp('parent_whatsapp_intro_sent_at')->nullable()->after('notify_parent2_email');
            }
        });

        // Grandfather students who already have a parent mobile — do not block them.
        $students = DB::table('students')
            ->whereNull('parent_whatsapp_intro_sent_at')
            ->get(['id', 'parent1_mobile', 'parent2_mobile']);

        foreach ($students as $student) {
            $hasParent = StudentIdentity::normalizeMobile($student->parent1_mobile) !== null
                || StudentIdentity::normalizeMobile($student->parent2_mobile) !== null;

            if (! $hasParent) {
                continue;
            }

            DB::table('students')
                ->where('id', $student->id)
                ->update([
                    'parent_whatsapp_intro_sent_at' => now(),
                    'updated_at' => now(),
                ]);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('students') || ! Schema::hasColumn('students', 'parent_whatsapp_intro_sent_at')) {
            return;
        }

        Schema::table('students', function (Blueprint $table) {
            $table->dropColumn('parent_whatsapp_intro_sent_at');
        });
    }
};
