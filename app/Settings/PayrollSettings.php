<?php

namespace App\Settings;

use Spatie\LaravelSettings\Settings;

class PayrollSettings extends Settings
{
    /** an employee's advances in a month may not exceed this share of their base salary (an employee may have their own) */
    public float $advance_limit_percent;

    public static function group(): string
    {
        return 'payroll';
    }
}
