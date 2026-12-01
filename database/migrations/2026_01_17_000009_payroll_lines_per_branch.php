<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A salary split over branches shows in each branch's payroll with that branch's amount: a payroll line now names
 * the branch bearing it (an employee may have one line per branch in a month). Replaces the per-line parts, which
 * no payroll had used yet.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payroll_lines', function (Blueprint $table) {
            $table->foreignId('location_id')->nullable()->after('contact_id')->constrained()->nullOnDelete();
        });

        // existing lines: the payroll's branch, else the employee's
        DB::table('payroll_lines')->orderBy('payroll_lines.id')->select(['payroll_lines.id', 'payroll_runs.location_id as run_location', 'employee_profiles.location_id as home'])
            ->join('payroll_runs', 'payroll_runs.id', '=', 'payroll_lines.payroll_run_id')
            ->leftJoin('employee_profiles', 'employee_profiles.contact_id', '=', 'payroll_lines.contact_id')
            ->get()->each(fn ($row) => DB::table('payroll_lines')->where('id', $row->id)->update(['location_id' => $row->run_location ?? $row->home]));

        Schema::table('payroll_lines', function (Blueprint $table) {
            $table->unique(['payroll_run_id', 'contact_id', 'location_id']);
        });
        Schema::table('payroll_lines', function (Blueprint $table) {
            $table->dropUnique(['payroll_run_id', 'contact_id']);
        });

        Schema::dropIfExists('payroll_line_parts');
    }

    public function down(): void
    {
        Schema::create('payroll_line_parts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_line_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained();
            $table->decimal('amount', 18, 4);
            $table->foreignId('payment_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique(['payroll_line_id', 'location_id']);
        });
        Schema::table('payroll_lines', function (Blueprint $table) {
            $table->unique(['payroll_run_id', 'contact_id']);
        });
        Schema::table('payroll_lines', function (Blueprint $table) {
            $table->dropUnique(['payroll_run_id', 'contact_id', 'location_id']);
            $table->dropConstrainedForeignId('location_id');
        });
    }
};
