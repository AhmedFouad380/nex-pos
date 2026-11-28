<?php

namespace App\Domain\Payroll\Services;

use App\Domain\CRM\Models\Contact;
use App\Domain\Payroll\Enums\AdvanceRequestStatus;
use App\Domain\Payroll\Models\AdvanceRequest;
use App\Domain\Payroll\Models\EmployeeAdvance;
use App\Settings\PayrollSettings;
use App\Support\Decimal;
use App\Support\DomainException;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;

/**
 * حد السلف الشهري: an employee's advances in a calendar month — those paid (not voided) plus requests approved and
 * not yet paid — may not exceed a share of their base salary: their own %, else the business default.
 * Without a base salary there is no limit to measure against, so no advance at all until a manager sets it.
 */
final class AdvanceLimit
{
    /**
     * @return array{salary: ?BigDecimal, percent: float, limit: ?BigDecimal, taken: BigDecimal, available: ?BigDecimal}
     */
    public function for(Contact $employee, CarbonInterface $date, ?int $exceptRequestId = null): array
    {
        $profile = $employee->employeeProfile;
        $salary = $profile && Decimal::of($profile->base_salary ?? 0)->isPositive() ? Decimal::of($profile->base_salary) : null;
        $percent = $profile?->advance_limit_percent !== null ? (float) $profile->advance_limit_percent : (float) app(PayrollSettings::class)->advance_limit_percent;
        $from = $date->copy()->startOfMonth();
        $to = $date->copy()->endOfMonth();

        $paid = Decimal::of(EmployeeAdvance::query()->where('contact_id', $employee->id)->whereNull('voided_at')
            ->whereBetween('advance_date', [$from, $to])->sum('amount'));
        $approved = AdvanceRequest::query()->where('contact_id', $employee->id)->where('status', AdvanceRequestStatus::Approved)
            ->whereBetween('decided_at', [$from, $to])->when($exceptRequestId, fn ($q) => $q->whereKeyNot($exceptRequestId))->get()
            ->reduce(fn (BigDecimal $sum, AdvanceRequest $r) => $sum->plus(Decimal::of($r->payableAmount())), BigDecimal::zero());
        $taken = $paid->plus($approved);
        $limit = $salary?->multipliedBy(Decimal::of($percent))->dividedBy(100, 4, RoundingMode::Down);

        return ['salary' => $salary, 'percent' => $percent, 'limit' => $limit, 'taken' => $taken,
            'available' => $limit ? BigDecimal::max(BigDecimal::zero(), $limit->minus($taken)) : null];
    }

    /** @param bool $self the employee asking for themselves (the message speaks to them) */
    public function assert(Contact $employee, string|int|float $amount, CarbonInterface $date, ?int $exceptRequestId = null, bool $self = false): void
    {
        $figures = $this->for($employee, $date, $exceptRequestId);
        if ($figures['limit'] === null) {
            throw new DomainException($self ? __('payroll.errors.own_salary_not_set') : __('payroll.errors.salary_not_set', ['name' => $employee->name]));
        }
        if (Decimal::of($amount)->isGreaterThan($figures['available'])) {
            $money = fn (BigDecimal $v) => number_format((float) (string) $v, 2);
            throw new DomainException(__('payroll.errors.advance_over_limit', [
                'name' => $employee->name, 'limit' => $money($figures['limit']), 'percent' => rtrim(rtrim(number_format($figures['percent'], 2), '0'), '.'),
                'taken' => $money($figures['taken']), 'available' => $money($figures['available']),
            ]));
        }
    }
}
