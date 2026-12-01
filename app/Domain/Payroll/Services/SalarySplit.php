<?php

namespace App\Domain\Payroll\Services;

use App\Domain\CRM\Models\Contact;
use App\Domain\Foundation\Models\Location;
use App\Domain\Payroll\Models\EmployeeSalarySplit;
use App\Domain\Payroll\Models\PayrollLine;
use App\Support\Decimal;
use App\Support\DomainException;

/**
 * توزيع الراتب على الفروع: fixed amounts other branches bear of an employee's salary; the rest — and every
 * addition, deduction and advance installment — stays on the employee's own branch. A payroll line keeps its
 * own copy (editable for that month); each part is paid by its own voucher from its branch.
 */
final class SalarySplit
{
    /**
     * The employee's standing split, without their own branch.
     *
     * @return list<array{location_id: int, amount: string}>
     */
    public function partsFor(Contact $employee, ?int $homeLocationId): array
    {
        $profile = $employee->employeeProfile;
        if ($profile === null) {
            return [];
        }

        return $profile->salarySplits()->orderBy('location_id')->get()
            ->reject(fn (EmployeeSalarySplit $split) => $split->location_id === $homeLocationId || ! Decimal::of($split->amount)->isPositive())
            ->map(fn (EmployeeSalarySplit $split) => ['location_id' => $split->location_id, 'amount' => Decimal::toDb($split->amount)])
            ->values()->all();
    }

    /**
     * Replaces a line's parts. Zero amounts are dropped; a part on the employee's own branch or the same branch
     * twice is refused.
     *
     * @param  iterable<array{location_id?: mixed, amount?: mixed}>  $parts
     */
    public function sync(PayrollLine $line, iterable $parts): void
    {
        $line->loadMissing(['run', 'contact.employeeProfile']);
        $home = $line->homeLocationId();
        $rows = [];
        foreach ($parts as $part) {
            $location = filled($part['location_id'] ?? null) ? (int) $part['location_id'] : null;
            $amount = Decimal::of(filled($part['amount'] ?? null) ? $part['amount'] : 0);
            if ($location === null || ! $amount->isPositive()) {
                continue;
            }
            if ($amount->isNegative()) {
                throw new DomainException(__('finance.errors.non_positive_amount'));
            }
            if ($location === $home) {
                throw new DomainException(__('payroll.errors.split_on_home', ['name' => $line->contact->name]));
            }
            if (isset($rows[$location])) {
                throw new DomainException(__('payroll.errors.split_branch_twice', ['name' => $line->contact->name,
                    'branch' => Location::query()->whereKey($location)->value('name')]));
            }
            $rows[$location] = ['location_id' => $location, 'amount' => Decimal::toDb($amount)];
        }

        $line->parts()->delete();
        $line->parts()->createMany(array_values($rows));
        $line->unsetRelation('parts');
    }

    /** The other branches' parts can't be more than the net: deductions come off the employee's own branch first. */
    public function assertCovered(PayrollLine $line): void
    {
        $line->loadMissing(['parts', 'contact']);
        if ($line->homeAmount()->isNegative()) {
            throw new DomainException(__('payroll.errors.split_exceeds_net', ['name' => $line->contact->name,
                'net' => Decimal::toDb($line->net, 2), 'parts' => Decimal::toDb(Decimal::of($line->net)->minus($line->homeAmount()), 2)]));
        }
    }
}
