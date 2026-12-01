<?php

namespace App\Domain\Payroll\Actions;

use App\Domain\CashManagement\Services\BranchCash;
use App\Domain\Finance\Actions\RecordPayment;
use App\Domain\Finance\Data\PaymentData;
use App\Domain\Finance\Enums\AccountSubType;
use App\Domain\Finance\Enums\PaymentDirection;
use App\Domain\Finance\Models\Account;
use App\Domain\Finance\Models\PaymentMethod;
use App\Domain\Foundation\Models\Location;
use App\Domain\Payroll\Models\PayrollLine;
use App\Domain\Payroll\Models\PayrollLinePart;
use App\Domain\Payroll\Models\PayrollRun;
use App\Domain\Payroll\Services\PayrollTotals;
use App\Support\Decimal;
use App\Support\DomainException;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Hands salaries over: a payment voucher per employee for their net — from the chosen cash box / bank, else from
 * the box of their branch. A salary split over branches gets a voucher per part, each from its own branch's box.
 * Every box must hold what is paid from it. Pays every unpaid line, or only the ones picked (the rest later).
 */
final class PayPayroll
{
    public function __construct(
        private readonly RecordPayment $payments,
        private readonly PayrollTotals $totals,
    ) {}

    /**
     * @param  ?list<int>  $lineIds  null = every unpaid line
     * @param  ?int  $accountId  the box the employees' own-branch parts come from (null: each from their branch box)
     * @return int number of salaries paid
     */
    public function handle(PayrollRun $run, int $paymentMethodId, ?array $lineIds = null, ?CarbonInterface $paidAt = null,
        ?int $accountId = null, ?int $cashSessionId = null): int
    {
        return DB::transaction(function () use ($run, $paymentMethodId, $lineIds, $paidAt, $accountId, $cashSessionId) {
            $run = PayrollRun::query()->lockForUpdate()->findOrFail($run->id);
            if ($run->voided_at !== null) {
                throw new DomainException(__('payroll.errors.already_voided'));
            }
            if (! $run->status->isPosted()) {
                throw new DomainException(__('payroll.errors.not_approved'));
            }
            $lines = $run->lines()->with(['contact.employeeProfile', 'parts.location', 'run'])
                ->when($lineIds !== null, fn ($query) => $query->whereKey($lineIds))
                ->get()->reject->isPaid();
            if ($lines->isEmpty()) {
                throw new DomainException(__('payroll.errors.nothing_to_pay'));
            }
            if ($accountId !== null && ! Account::query()->whereKey($accountId)->where('is_postable', true)->where('is_active', true)
                ->whereIn('sub_type', [AccountSubType::Cash, AccountSubType::Bank])->usableBy(auth()->user())->exists()) {
                throw new DomainException(__('payroll.errors.box_not_allowed'));
            }

            $plan = $this->plan($lines->all(), PaymentMethod::query()->findOrFail($paymentMethodId), $accountId,
                $run->location_id ?? Location::query()->orderBy('id')->value('id'));
            foreach ($this->boxes($plan) as $box) {
                if ($box['needed']->isGreaterThan($box['balance'])) {
                    throw new DomainException(__('payroll.errors.box_not_enough', ['box' => $box['box']->name,
                        'balance' => number_format((float) (string) $box['balance'], 2), 'needed' => number_format((float) (string) $box['needed'], 2)]));
                }
            }

            $note = __('payroll.salary_for', ['month' => $run->periodLabel(), 'number' => $run->number]);
            foreach ($plan as $item) {
                $payment = $this->payments->handle(new PaymentData(
                    direction: PaymentDirection::Out,
                    paymentMethodId: $paymentMethodId,
                    amount: Decimal::toDb($item['amount']),
                    contactId: $item['line']->contact_id,
                    locationId: $item['location_id'],
                    paidAt: $paidAt ?? now(),
                    accountId: $item['part'] ? null : $accountId,
                    cashSessionId: $item['part'] ? null : $cashSessionId,
                    reference: $run->number,
                    note: $item['part'] ? $note.' — '.__('payroll.branch_part', ['branch' => $item['part']->location->name]) : $note,
                ));
                ($item['part'] ?? $item['line'])->update(['payment_id' => $payment->id]);
            }
            $this->totals->refresh($run);

            return $lines->count();
        });
    }

    /**
     * What gets paid from where: the employee's own-branch part from the chosen box (or their branch box), each
     * other branch's part from that branch's box.
     *
     * @param  list<PayrollLine>  $lines
     * @return list<array{line: PayrollLine, part: ?PayrollLinePart, location_id: int, amount: BigDecimal, box: int}>
     */
    private function plan(array $lines, PaymentMethod $method, ?int $accountId, ?int $fallbackLocation): array
    {
        $plan = [];
        foreach ($lines as $line) {
            if (! $line->homePaid()) {
                $location = $line->homeLocationId() ?? $fallbackLocation;
                $plan[] = ['line' => $line, 'part' => null, 'location_id' => $location, 'amount' => $line->homeAmount(),
                    'box' => $accountId ?? $this->payments->accountFor($method, $location)];
            }
            foreach ($line->parts as $part) {
                if ($part->payment_id === null && Decimal::of($part->amount)->isPositive()) {
                    $plan[] = ['line' => $line, 'part' => $part, 'location_id' => $part->location_id, 'amount' => Decimal::of($part->amount),
                        'box' => $this->payments->accountFor($method, $part->location_id)];
                }
            }
        }

        return $plan;
    }

    /**
     * Before paying: each box the salaries would come from, what it holds and what they take from it.
     *
     * @param  ?list<int>  $lineIds
     * @return list<array{box: Account, balance: BigDecimal, needed: BigDecimal}>
     */
    public function preview(PayrollRun $run, ?int $paymentMethodId, ?array $lineIds, ?int $accountId): array
    {
        $method = $paymentMethodId ? PaymentMethod::query()->find($paymentMethodId) : null;
        if ($method === null) {
            return [];
        }
        $lines = $run->lines()->with(['contact.employeeProfile', 'parts.location', 'run'])
            ->when($lineIds !== null, fn ($query) => $query->whereKey($lineIds))->get()->reject->isPaid();

        return rescue(fn () => $this->boxes($this->plan($lines->all(), $method, $accountId,
            $run->location_id ?? Location::query()->orderBy('id')->value('id'))), [], false);
    }

    /**
     * @param  list<array{amount: BigDecimal, box: int}>  $plan
     * @return list<array{box: Account, balance: BigDecimal, needed: BigDecimal}>
     */
    private function boxes(array $plan): array
    {
        $needed = [];
        foreach ($plan as $item) {
            $needed[$item['box']] = ($needed[$item['box']] ?? BigDecimal::zero())->plus($item['amount']);
        }
        $boxes = Account::query()->whereKey(array_keys($needed))->whereIn('sub_type', [AccountSubType::Cash, AccountSubType::Bank])->orderBy('code')->get();
        $balances = app(BranchCash::class)->balances($boxes->modelKeys());

        return $boxes->map(fn (Account $box) => ['box' => $box, 'balance' => $balances[$box->id], 'needed' => $needed[$box->id]])->all();
    }
}
