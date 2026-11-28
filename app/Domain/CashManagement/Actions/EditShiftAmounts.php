<?php

namespace App\Domain\CashManagement\Actions;

use App\Domain\CashManagement\Enums\CashSessionStatus;
use App\Domain\CashManagement\Models\CashSession;
use App\Domain\Finance\Services\Posting;
use App\Support\Decimal;
use App\Support\DomainException;
use Illuminate\Support\Facades\DB;

/**
 * تعديل مبالغ الوردية: a manager corrects the expected and counted cash of a closed shift (a wrong count, an
 * operation that belonged to another shift). The shortage / overage and its entry follow; the reason is added
 * to the closing note, and the activity log keeps who changed what (old → new).
 * Not once its cash was received: cancel the receipt first, since it moved the counted amount.
 */
final class EditShiftAmounts
{
    public function handle(CashSession $session, string|int|float $expected, string|int|float $counted, string $reason): CashSession
    {
        if ($session->status !== CashSessionStatus::Closed) {
            throw new DomainException(__('cash.errors.session_not_closed'));
        }
        if ($session->received_at !== null) {
            throw new DomainException(__('cash.errors.edit_after_receipt'));
        }
        $counted = Decimal::of($counted);
        if ($counted->isNegative()) {
            throw new DomainException(__('finance.errors.non_positive_amount'));
        }
        if (trim($reason) === '') {
            throw new DomainException(__('cash.errors.reason_required'));
        }
        $expected = Decimal::of($expected);

        return DB::transaction(function () use ($session, $expected, $counted, $reason) {
            $line = __('cash.amounts_edited', [
                'user' => auth()->user()?->name ?? '—', 'at' => now()->format('Y-m-d H:i'), 'reason' => trim($reason),
                'expected' => number_format((float) $session->expected_cash, 2).' → '.number_format((float) (string) $expected, 2),
                'counted' => number_format((float) $session->counted_cash, 2).' → '.number_format((float) (string) $counted, 2),
            ]);
            $session->update([
                'expected_cash' => Decimal::toDb($expected),
                'counted_cash' => Decimal::toDb($counted),
                'difference' => Decimal::toDb($counted->minus($expected)),
                'closing_note' => trim(($session->closing_note ? $session->closing_note."\n" : '').$line),
            ]);
            app(Posting::class)->sync($session);

            return $session;
        });
    }
}
