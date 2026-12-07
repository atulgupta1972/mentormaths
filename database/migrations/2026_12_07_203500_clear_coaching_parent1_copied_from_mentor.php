<?php

use App\Support\EnrollmentSource;
use App\Support\StudentIdentity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('students')) {
            Schema::table('students', function (Blueprint $table) {
                $table->string('parent1_name')->nullable()->change();
                $table->string('parent1_mobile', 15)->nullable()->change();
            });
        }

        if (Schema::hasTable('registration_requests')) {
            Schema::table('registration_requests', function (Blueprint $table) {
                $table->string('parent1_name')->nullable()->change();
                $table->string('parent1_mobile', 15)->nullable()->change();
            });
        }

        if (! Schema::hasTable('students') || ! Schema::hasTable('coaching_class_teachers')) {
            return;
        }

        $this->clearCopiedMentorParent1('students', clearEmail: false);

        if (Schema::hasTable('registration_requests')) {
            $this->clearCopiedMentorParent1('registration_requests', clearEmail: true);
        }
    }

    public function down(): void
    {
        // Data cleanup is irreversible. Column nullability left as-is.
    }

    private function clearCopiedMentorParent1(string $table, bool $clearEmail): void
    {
        $rows = DB::table($table)
            ->where('enrollment_source', EnrollmentSource::COACHING)
            ->whereNotNull('coaching_class_teacher_id')
            ->whereNotNull('parent1_mobile')
            ->where('parent1_mobile', '!=', '')
            ->get([
                'id',
                'parent1_mobile',
                'coaching_class_teacher_id',
            ]);

        if ($rows->isEmpty()) {
            return;
        }

        $teacherMobiles = DB::table('coaching_class_teachers')
            ->whereIn('id', $rows->pluck('coaching_class_teacher_id')->unique()->filter()->all())
            ->pluck('mobile', 'id');

        foreach ($rows as $row) {
            $teacherMobile = $teacherMobiles[$row->coaching_class_teacher_id] ?? null;
            $parentMobile = StudentIdentity::normalizeMobile($row->parent1_mobile);
            $mentorMobile = StudentIdentity::normalizeMobile($teacherMobile);

            if ($parentMobile === null || $mentorMobile === null || $parentMobile !== $mentorMobile) {
                continue;
            }

            $payload = [
                'parent1_name' => null,
                'parent1_mobile' => null,
                'notify_parent1_mobile' => false,
                'updated_at' => now(),
            ];

            if ($clearEmail) {
                $payload['parent1_email'] = null;
            }

            DB::table($table)->where('id', $row->id)->update($payload);
        }
    }
};
