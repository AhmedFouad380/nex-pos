<?php

namespace App\Domain\CashManagement\Actions;

use App\Domain\CashManagement\Models\CashHandover;
use App\Domain\CashManagement\Models\CashSession;
use App\Domain\CashManagement\Services\BranchCash;
use App\Domain\CashManagement\Services\CashSessionSummary;
use App\Domain\Finance\Actions\TransferBetweenAccounts;
use App\Domain\Foundation\Models\Location;
use App\Support\Decimal;
use App\Support\DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * استلام ورديات الفرع: a manager / the accountant takes cash out of a branch drawer (an account transfer from the
 * branch box), receiving at once every shift closed there since the last receipt. Since each shift opens with what
 * the one before it counted, the drawer holds the last shift's counted cash — not the sum of them all.
 * With a shift open, the cash comes out of that shift's drawer (its expected cash goes down) and nothing stays as float.
 */
final class ReceiveBranchCash
{
    public function __construct(
        private readonly BranchCash $cash,
        private readonly CashSessionSummary $summary,
        private readonly TransferBetweenAccounts $transfers,
    ) {}

    /** @return Collection<int, CashSession> closed shifts of the branch waiting for a receipt, oldest first */
    public function pending(int $locationId): Collection
    {
        return CashSession::query()->awaitingReceipt()
            ->whereHas('cashRegister', fn ($query) => $query->where('location_id', $locationId))
            ->with(['user', 'cashRegister'])->orderBy('closed_at')->orderBy('id')->get();
    }

    public function handle(int $locationId, string|int|float $amount, ?int $toAccountId, string|int|float $keptFloat = 0, ?string $note = null): CashHandover
    {
        $amount = Decimal::of($amount);
        $kept = Decimal::of($keptFloat);
        if ($amount->isNegative() || $kept->isNegative()) {
            throw new DomainException(__('finance.errors.non_positive_amount'));
        }
        if ($amount->isPositive() && $toAccountId === null) {
            throw new DomainException(__('cash.errors.receipt_needs_box'));
        }

        return DB::transaction(function () use ($locationId, $amount, $kept, $toAccountId, $note) {
            Location::query()->whereKey($locationId)->lockForUpdate()->firstOrFail();
            $open = $this->cash->openShift($locationId);
            $open = $open ? CashSession::query()->lockForUpdate()->find($open->id) : null;
            $pending = $this->pending($locationId);
            $drawer = $open ? $this->summary->expectedCash($open) : $this->cash->drawerNow($locationId);

            if ($open === null && $pending->isEmpty() && ! $drawer->isPositive()) {
                throw new DomainException(__('cash.errors.nothing_to_receive'));
            }
            if ($open !== null) {
                $kept = $drawer->minus($amount); // the shift goes on with the rest
                if ($amount->isGreaterThan($drawer)) {
                    throw new DomainException(__('cash.errors.drawer_short', ['amount' => number_format((float) (string) $amount, 2),
                        'available' => number_format((float) (string) $drawer, 2)]));
                }
            } elseif ($amount->plus($kept)->isGreaterThan($drawer)) {
                throw new DomainException(__('cash.errors.receipt_above_drawer', ['drawer' => number_format((float) (string) $drawer, 2)]));
            }

            $box = $this->cash->boxFor($locationId) ?? throw new DomainException(__('cash.errors.no_cash_method'));
            $branch = Location::query()->whereKey($locationId)->value('name');
            $transfer = $amount->isPositive()
                ? $this->transfers->handle($box, (int) $toAccountId, Decimal::toDb($amount), now(), __('cash.handover_note', ['branch' => $branch]))
                : null;

            $handover = CashHandover::query()->create([
                'location_id' => $locationId, 'received_by' => auth()->id(), 'received_at' => now(),
                'drawer_cash' => Decimal::toDb($drawer), 'amount' => Decimal::toDb($amount), 'kept_float' => Decimal::toDb($kept),
                'to_account_id' => $amount->isPositive() ? $toAccountId : null, 'account_transfer_id' => $transfer?->id,
                'cash_session_id' => $open?->id, 'note' => $note,
            ]);
            CashSession::query()->whereKey($pending->modelKeys())->update(['cash_handover_id' => $handover->id]);

            return $handover;
        });
    }

    /**
     * Undoes a receipt: its transfer is voided and its shifts wait again. Only the last receipt of the branch, before
     * any shift opened after it, and — when taken out of a shift — while that shift is still open (its closing count
     * already reflects the cash taken).
     */
    public function cancel(CashHandover $handover): CashHandover
    {
        if ($handover->voided_at !== null) {
            throw new DomainException(__('finance.errors.already_voided'));
        }
        $later = CashHandover::query()->where('location_id', $handover->location_id)->whereNull('voided_at')->where('id', '>', $handover->id)->exists();
        $openedAfter = CashSession::query()->whereHas('cashRegister', fn ($q) => $q->where('location_id', $handover->location_id))
            ->where('opened_at', '>=', $handover->received_at)->whereKeyNot($handover->cash_session_id ?? 0)
            ->where(fn ($q) => $q->whereNull('cash_handover_id')->orWhere('cash_handover_id', '!=', $handover->id))->exists();
        $fromClosed = $handover->fromSession && $handover->fromSession->status->value === 'closed';
        if ($later || $openedAfter || $fromClosed) {
            throw new DomainException(__('cash.errors.handover_locked'));
        }

        return DB::transaction(function () use ($handover) {
            if ($handover->transfer && $handover->transfer->voided_at === null) {
                $this->transfers->void($handover->transfer);
            }
            CashSession::query()->where('cash_handover_id', $handover->id)->update(['cash_handover_id' => null]);
            $handover->update(['voided_at' => now()]);

            return $handover;
        });
    }
}
