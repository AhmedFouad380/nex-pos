<?php

namespace App\Domain\CashManagement\Actions;

use App\Domain\CashManagement\Enums\CashSessionStatus;
use App\Domain\CashManagement\Models\CashSession;
use App\Domain\CRM\Enums\ContactType;
use App\Domain\CRM\Models\Contact;
use App\Domain\Finance\Actions\CreateExpense;
use App\Domain\Finance\Actions\RecordPayment;
use App\Domain\Finance\Data\PaymentData;
use App\Domain\Finance\Enums\PaymentDirection;
use App\Domain\Finance\Enums\PaymentMethodType;
use App\Domain\Finance\Models\PaymentMethod;
use App\Domain\Finance\Services\Posting;
use App\Domain\Payroll\Actions\GiveAdvance;
use App\Support\Decimal;
use App\Support\DomainException;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * إضافة عملية للوردية: a manager records, on a shift, a cash operation someone forgot (a voucher, an advance, an
 * expense), in cash from the branch box. On a closed shift its expected cash moves by the amount (keeping any
 * manual correction), with the shortage / overage and its entry; a note says who added what.
 * Not once the shift's cash was received: cancel the receipt first.
 */
final class AddShiftOperation
{
    public const KINDS = ['payment', 'receipt', 'advance', 'expense'];

    /**
     * @param  array{amount: string|int|float, contact_id?: ?int, counter_account_id?: ?int, expense_category_id?: ?int,
     *     at?: ?CarbonInterface, note?: ?string}  $data
     */
    public function handle(CashSession $session, string $kind, array $data): CashSession
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new DomainException(__('cash.errors.unknown_operation'));
        }
        if ($session->cash_handover_id !== null) {
            throw new DomainException(__('cash.errors.edit_after_receipt'));
        }
        $amount = Decimal::of($data['amount']);
        if (! $amount->isPositive()) {
            throw new DomainException(__('finance.errors.non_positive_amount'));
        }
        $cash = PaymentMethod::query()->where('type', PaymentMethodType::Cash)->where('is_active', true)->orderBy('sort')->first()
            ?? throw new DomainException(__('cash.errors.no_cash_method'));
        $session->loadMissing('cashRegister');
        $location = $session->cashRegister->location_id;
        $closed = $session->status === CashSessionStatus::Closed;
        $at = $data['at'] ?? ($closed ? $session->closed_at : now());
        $note = $data['note'] ?? null;

        return DB::transaction(function () use ($session, $kind, $data, $amount, $cash, $location, $closed, $at, $note) {
            $number = match ($kind) {
                'payment', 'receipt' => app(RecordPayment::class)->handle(new PaymentData(
                    direction: $kind === 'receipt' ? PaymentDirection::In : PaymentDirection::Out, paymentMethodId: $cash->id,
                    amount: Decimal::toDb($amount), contactId: $data['contact_id'] ?? null, counterAccountId: $data['counter_account_id'] ?? null,
                    locationId: $location, paidAt: $at, cashSessionId: $session->id, note: $note,
                    // a customer / supplier voucher settles their oldest open documents; an employee's just moves their account
                    autoAllocate: filled($data['contact_id'] ?? null) && Contact::query()->whereKey($data['contact_id'])->value('type') !== ContactType::Employee->value,
                ))->number,
                'advance' => app(GiveAdvance::class)->handle(['contact_id' => (int) ($data['contact_id'] ?? 0), 'location_id' => $location,
                    'amount' => Decimal::toDb($amount), 'payment_method_id' => $cash->id, 'advance_date' => $at, 'cash_session_id' => $session->id,
                    'note' => $note])->number,
                'expense' => app(CreateExpense::class)->handle(['location_id' => $location, 'expense_category_id' => $data['expense_category_id'] ?? null,
                    'amount' => Decimal::toDb($amount), 'expense_date' => $at, 'cash_session_id' => $session->id, 'note' => $note],
                    ['payment_method_id' => $cash->id])->number,
            };

            $line = __('cash.operation_added', ['user' => auth()->user()?->name ?? '—', 'at' => now()->format('Y-m-d H:i'),
                'kind' => __('cash.operation_kinds.'.$kind), 'number' => $number, 'amount' => number_format((float) (string) $amount, 2)]);
            $attributes = ['closing_note' => trim(($session->closing_note ? $session->closing_note."\n" : '').$line)];
            if ($closed) {
                $expected = Decimal::of($session->expected_cash ?? 0);
                $expected = $kind === 'receipt' ? $expected->plus($amount) : $expected->minus($amount);
                $attributes += ['expected_cash' => Decimal::toDb($expected),
                    'difference' => Decimal::toDb(Decimal::of($session->counted_cash ?? 0)->minus($expected))];
            }
            $session->update($attributes);
            if ($closed) {
                app(Posting::class)->sync($session);
            }

            return $session;
        });
    }
}
