<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The job form has offered "Hire an Alumnus" all along, but the column's check
 * constraint never allowed the value, so submitting one failed.
 */
return new class extends Migration
{
    private const TYPES = ['full_time', 'part_time', 'contract', 'internship', 'remote'];

    public function up(): void
    {
        $this->allow([...self::TYPES, 'hire_alumnus']);
    }

    public function down(): void
    {
        DB::table('alumni_jobs')->where('type', 'hire_alumnus')->update(['type' => 'contract']);

        $this->allow(self::TYPES);
    }

    private function allow(array $types): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $list = implode(', ', array_map(fn (string $type) => "'{$type}'", $types));

            DB::statement('ALTER TABLE alumni_jobs DROP CONSTRAINT IF EXISTS alumni_jobs_type_check');
            DB::statement("ALTER TABLE alumni_jobs ADD CONSTRAINT alumni_jobs_type_check CHECK (type IN ({$list}))");

            return;
        }

        Schema::table('alumni_jobs', function (Blueprint $table) use ($types) {
            $table->enum('type', $types)->change();
        });
    }
};
