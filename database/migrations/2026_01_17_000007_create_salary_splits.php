<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A salary borne by several branches (the accountant…): fixed amounts per other branch on the employee, the rest
 * on their own branch. Each payroll line keeps its own copy, each part paid by its own voucher from its branch.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_salary_splits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_profile_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->decimal('amount', 18, 4);
            $table->timestamps();
            $table->unique(['employee_profile_id', 'location_id']);
        });

        Schema::create('payroll_line_parts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_line_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained();
            $table->decimal('amount', 18, 4);
            $table->foreignId('payment_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique(['payroll_line_id', 'location_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_line_parts');
        Schema::dropIfExists('employee_salary_splits');
    }
};
