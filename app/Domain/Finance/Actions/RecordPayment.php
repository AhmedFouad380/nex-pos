<?php

namespace App\Domain\Finance\Actions;

use App\Domain\CashManagement\Enums\CashSessionStatus;
use App\Domain\CashManagement\Models\CashSession;
use App\Domain\CashManagement\Services\BranchCash;
use App\Domain\CashManagement\Services\CashSessionSummary;
use App\Domain\CashManagement\Services\ShiftLink;
use App\Domain\Finance\Data\PaymentData;
use App\Domain\Finance\Enums\AccountSubType;
use App\Domain\Finance\Enums\PaymentDirection;
use App\Domain\Finance\Enums\PaymentMethodType;
use App\Domain\Finance\Models\Account;
use App\Domain\Finance\Models\Payment;
use App\Domain\Finance\Models\PaymentMethod;
use App\Domain\Finance\Services\Posting;
use App\Domain\Foundation\Services\DocumentNumberGenerator;
use App\Domain\Shared\Enums\DocumentType;
use App\Support\Decimal;
use App\Support\DomainException;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Records money received (receipt voucher, RV-) or paid (payment voucher, PV-) and allocates it to
 * documents. Whatever is not allocated stays on the contact as an advance.
 */
final class RecordPayment
{
    public function __construct(private readonly DocumentNumberGenerator $numbers) {}

    public function handle(PaymentData $data): Payment
    {
        $amount = Decimal::of($data->amount);
        if (! $amount->isPositive()) {
            throw new DomainException(__('finance.errors.non_positive_amount'));
        }
        if ($data->contactId === null && $data->counterAccountId === null) {
            throw new DomainException(__('finance.errors.contact_or_account_required'));
        }

        return DB::transaction(function () use ($data, $amount) {
            $method = PaymentMethod::query()->findOrFail($data->paymentMethodId);
            $branchAccountId = $data->accountId === null ? $this->accountFor($method, $data->locationId) : $this->branchAccount($method, $data->locationId);
            $accountId = $data->accountId ?? $this->defaultAccountFor($method, $data->locationId, $data->cashSessionId, $data->paidAt);
            $cashSessionId = $data->cashSessionId
                ?? app(ShiftLink::class)->resolve($data->locationId, $method, $accountId, $branchAccountId, $data->paidAt);
            if ($cashSessionId !== null && $data->direction === PaymentDirection::Out && $method->type === PaymentMethodType::Cash && ! ShiftLink::suspended()) {
                $this->assertDrawerCovers($cashSessionId, $amount);
            }
            if ($cashSessionId === null && $data->direction === PaymentDirection::Out && $method->type === PaymentMethodType::Cash
                && $accountId !== $branchAccountId && ! ShiftLink::suspended()) {
                $this->assertBoxCovers($accountId, $amount);
            }

            $payment = Payment::query()->create([
                'number' => $this->numbers->next(
                    $data->direction === PaymentDirection::In ? DocumentType::ReceiptVoucher : DocumentType::PaymentVoucher,
                    $data->locationId,
                ),
                'direction' => $data->direction,
                'contact_id' => $data->contactId,
                'counter_account_id' => $data->counterAccountId,
                'location_id' => $data->locationId,
                'cash_session_id' => $cashSessionId,
                'payment_method_id' => $method->id,
                'account_id' => $accountId,
                'amount' => Decimal::toDb($amount),
                'paid_at' => $data->paidAt ?? now(),
                'reference' => $data->reference,
                'cheque_number' => $data->chequeNumber,
                'cheque_date' => $data->chequeDate,
                'bank_name' => $data->bankName,
                'note' => $data->note,
                'created_by' => auth()->id(),
            ]);

            app(AllocatePayment::class)->handle($payment, $data->allocations, $data->autoAllocate);

            app(Posting::class)->sync($payment);

            return $payment->refresh();
        });
    }

    /**
     * Cash paid out during a shift comes from its drawer: never more than the drawer should hold now (opening cash +
     * cash taken − cash paid), whoever pays. The shift row is locked so two payments cannot both take the last pound.
     */
    private function assertDrawerCovers(int $cashSessionId, BigDecimal $amount): void
    {
        $session = CashSession::query()->lockForUpdate()->find($cashSessionId);
        if ($session === null || $session->status !== CashSessionStatus::Open) {
            return; // a forgotten operation added to a closed shift by a manager: what happened, happened
        }
        $available = app(CashSessionSummary::class)->expectedCash($session);
        if ($amount->isGreaterThan($available)) {
            throw new DomainException(__('cash.errors.drawer_short', [
                'amount' => number_format((float) (string) $amount, 2), 'available' => number_format((float) (string) $available, 2),
            ]));
        }
    }

    /** Cash paid out of a box (not a shift) never takes it below zero. The row is locked, as for the drawer. */
    private function assertBoxCovers(int $accountId, BigDecimal $amount): void
    {
        $box = Account::query()->whereKey($accountId)->where('sub_type', AccountSubType::Cash)->lockForUpdate()->first();
        if ($box === null) {
            return;
        }
        $balance = app(BranchCash::class)->balances([$box->id])[$box->id];
        if ($amount->isGreaterThan($balance)) {
            throw new DomainException(__('cash.errors.box_short', ['box' => $box->name,
                'amount' => number_format((float) (string) $amount, 2), 'balance' => number_format((float) (string) $balance, 2)]));
        }
    }

    /**
     * Where money goes when no box is named. Cash while a shift is open at the branch (and on the till) is the shift's.
     * With no shift, whoever may close other people's shifts uses the branch's خزنة; anyone else stays on the drawer,
     * where ShiftLink refuses them.
     */
    public function defaultAccountFor(PaymentMethod $method, ?int $locationId, ?int $cashSessionId = null, CarbonInterface|string|null $paidAt = null): int
    {
        $drawer = $this->branchAccount($method, $locationId);
        if ($method->type !== PaymentMethodType::Cash || $cashSessionId !== null || ShiftLink::suspended()
            || ($drawer !== null && app(ShiftLink::class)->openShiftFor($locationId, $method, $drawer, $drawer, $paidAt) !== null)
            || (auth()->user() !== null && ! auth()->user()->can('cash_register.close_others'))) {
            return $this->accountFor($method, $locationId);
        }

        return $this->boxFor($method, $locationId);
    }

    /** The branch's خزنة for cash when it has one, whatever shift is open (salaries); else as accountFor. */
    public function boxFor(PaymentMethod $method, ?int $locationId): int
    {
        return ($method->type === PaymentMethodType::Cash ? app(BranchCash::class)->safeFor($locationId) : null)
            ?? $this->accountFor($method, $locationId);
    }

    /** The money account a method uses at a location (its branch account, else its own). */
    public function accountFor(PaymentMethod $method, ?int $locationId): int
    {
        return $this->branchAccount($method, $locationId) ?? throw new DomainException(__('finance.errors.method_without_account', ['method' => $method->name]));
    }

    private function branchAccount(PaymentMethod $method, ?int $locationId): ?int
    {
        $accountId = $locationId
            ? DB::table('location_payment_method')->where('location_id', $locationId)->where('payment_method_id', $method->id)->value('account_id')
            : null;

        return ($accountId ?? $method->account_id) === null ? null : (int) ($accountId ?? $method->account_id);
    }
}
