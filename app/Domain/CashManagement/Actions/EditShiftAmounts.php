<?php

namespace App\Domain\CashManagement\Actions;

use App\Domain\CashManagement\Enums\CashSessionStatus;
use App\Domain\CashManagement\Models\CashSession;
use App\Domain\CashManagement\Services\CashSessionSummary;
use App\Domain\Finance\Services\Posting;
use App\Support\Decimal;
use App\Support\DomainException;
use Illuminate\Support\Facades\DB;

/**
 * تعديل مبالغ الوردية: a manager corrects the opening cash of a shift (open or closed) and, once closed, its expected
 * and counted cash (the expected follows the opening cash and the shift's operations unless given), and with them
 * the shortage / overage and its entry. The reason is added to the closing note; the activity log keeps who changed what.
 * Not once its cash was received: cancel the receipt first, since it moved the counted amount.
 */
final class EditShiftAmounts
{
    public function __construct(private readonly CashSessionSummary $summary) {}

    public function handle(CashSession $session, string|int|float $openingFloat, string|int|float|null $counted, string $reason,
        string|int|float|null $expected = null): CashSession
    {
        if ($session->cash_handover_id !== null) {
            throw new DomainException(__('cash.errors.edit_after_receipt'));
        }
        $opening = Decimal::of($openingFloat);
        $closed = $session->status === CashSessionStatus::Closed;
        $counted = $closed ? Decimal::of($counted ?? $session->counted_cash ?? 0) : null;
        if ($opening->isNegative() || $counted?->isNegative()) {
            throw new DomainException(__('finance.errors.non_positive_amount'));
        }
        if (trim($reason) === '') {
            throw new DomainException(__('cash.errors.reason_required'));
        }

        return DB::transaction(function () use ($session, $opening, $counted, $closed, $reason, $expected) {
            $oldExpected = $session->expected_cash;
            $line = __('cash.amounts_edited', [
                'user' => auth()->user()?->name ?? '—', 'at' => now()->format('Y-m-d H:i'), 'reason' => trim($reason),
                'opening' => number_format((float) $session->opening_float, 2).' → '.number_format((float) (string) $opening, 2),
                'counted' => $closed ? number_format((float) $session->counted_cash, 2).' → '.number_format((float) (string) $counted, 2) : '—',
            ]);
            $session->opening_float = Decimal::toDb($opening);
            $expected = $closed ? ($expected !== null && $expected !== '' ? Decimal::of($expected) : $this->summary->expectedCash($session)) : null;
            if ($closed) {
                $line .= ' — '.__('Expected in drawer').' '.number_format((float) $oldExpected, 2).' → '.number_format((float) (string) $expected, 2);
            }
            $attributes = ['opening_float' => Decimal::toDb($opening), 'closing_note' => trim(($session->closing_note ? $session->closing_note."\n" : '').$line)];
            if ($closed) {
                $attributes += ['expected_cash' => Decimal::toDb($expected), 'counted_cash' => Decimal::toDb($counted),
                    'difference' => Decimal::toDb($counted->minus($expected))];
            }
            $session->update($attributes);
            if ($closed) {
                app(Posting::class)->sync($session);
                // the shift opened from this one carries the corrected count, while it is still open
                CashSession::query()->where('previous_session_id', $session->id)->where('status', CashSessionStatus::Open)
                    ->update(['opening_float' => Decimal::toDb($counted)]);
            }

            return $session;
        });
    }
}
