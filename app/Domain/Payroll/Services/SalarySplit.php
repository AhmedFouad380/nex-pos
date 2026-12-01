<?php

namespace App\Domain\Payroll\Services;

use App\Domain\CRM\Models\Contact;
use App\Domain\Payroll\Models\EmployeeSalarySplit;
use App\Support\Decimal;
use Brick\Math\BigDecimal;

/**
 * توزيع الراتب على الفروع: fixed amounts other branches bear of an employee's salary. The employee shows in each of
 * those branches' payrolls with that amount, and in their own branch's payroll with the rest — there with every
 * allowance and advance installment.
 */
final class SalarySplit
{
    /** The amount $locationId bears of the employee's salary, when it is another branch with a part of it. */
    public function shareFor(Contact $employee, ?int $locationId): ?BigDecimal
    {
        $profile = $employee->employeeProfile;
        if ($profile === null || $locationId === null || $locationId === $profile->location_id) {
            return null;
        }
        $split = $profile->salarySplits->firstWhere('location_id', $locationId);

        return $split && Decimal::of($split->amount)->isPositive() ? Decimal::of($split->amount) : null;
    }

    /** What stays on the employee's own branch: the salary less the other branches' parts. */
    public function homeSalary(Contact $employee): BigDecimal
    {
        $profile = $employee->employeeProfile;
        $parts = $profile->salarySplits
            ->reject(fn (EmployeeSalarySplit $split) => $split->location_id === $profile->location_id)
            ->reduce(fn (BigDecimal $sum, EmployeeSalarySplit $split) => $sum->plus(Decimal::of($split->amount)), Decimal::of(0));

        return BigDecimal::max(Decimal::of(0), Decimal::of($profile->base_salary ?? 0)->minus($parts));
    }
}
