<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        // advances of an employee in a month: at most this % of their base salary
        $this->migrator->add('payroll.advance_limit_percent', 50.0);
    }

    public function down(): void
    {
        $this->migrator->deleteIfExists('payroll.advance_limit_percent');
    }
};
