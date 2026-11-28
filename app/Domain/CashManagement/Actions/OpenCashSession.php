<?php

namespace App\Domain\CashManagement\Actions;

use App\Domain\CashManagement\Enums\CashSessionStatus;
use App\Domain\CashManagement\Models\CashRegister;
use App\Domain\CashManagement\Models\CashSession;
use App\Domain\CashManagement\Services\BranchCash;
use App\Domain\CashManagement\Services\ShiftCloseNotifier;
use App\Models\User;
use App\Support\Decimal;
use App\Support\DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Opens a shift for a cashier on a drawer. One open shift per drawer and per user.
 * The drawer is a chain: once the branch has a shift in this system, the next one opens with what the last one left
 * (BranchCash::carryOver) and the cashier does not type it. When they find a different amount, it is kept on the
 * shift and the managers are told; the opening cash stays what was handed over.
 */
final class OpenCashSession
{
    public function handle(CashRegister $register, User $user, string|int|float $openingFloat = 0, string|int|float|null $found = null): CashSession
    {
        if (! $register->is_active) {
            throw new DomainException(__('cash.errors.register_inactive'));
        }

        $session = DB::transaction(function () use ($register, $user, $openingFloat, $found) {
            CashRegister::query()->whereKey($register->id)->lockForUpdate()->first();

            $open = CashSession::query()->with('user')->where('cash_register_id', $register->id)->where('status', CashSessionStatus::Open)->first();
            if ($open !== null) {
                throw new DomainException(__('cash.errors.register_busy', ['register' => $register->location->name ?? $register->name,
                    'user' => $open->user->name ?? '—', 'since' => $open->opened_at->format('Y-m-d H:i')]));
            }
            if (CashSession::query()->where('user_id', $user->id)->where('status', CashSessionStatus::Open)->exists()) {
                throw new DomainException(__('cash.errors.user_has_session'));
            }

            $carry = app(BranchCash::class)->carryOver($register->location_id);
            $opening = $carry !== null ? Decimal::of($carry['amount']) : Decimal::of($openingFloat);
            $found = $found !== null && $found !== '' && $carry !== null && ! Decimal::of($found)->isEqualTo($opening) ? Decimal::of($found) : null;
            if ($found?->isNegative()) {
                throw new DomainException(__('finance.errors.non_positive_amount'));
            }

            return CashSession::query()->create([
                'cash_register_id' => $register->id,
                'user_id' => $user->id,
                'status' => CashSessionStatus::Open,
                'opened_at' => now(),
                'opening_float' => Decimal::toDb($opening),
                'previous_session_id' => $carry['session']->id ?? null,
                'found_cash' => $found ? Decimal::toDb($found) : null,
            ]);
        });

        if ($session->found_cash !== null) {
            rescue(fn () => app(ShiftCloseNotifier::class)->openedWithDifference($session));
        }

        return $session;
    }

    public static function currentFor(User $user): ?CashSession
    {
        return CashSession::query()->with('cashRegister.location')
            ->where('user_id', $user->id)->where('status', CashSessionStatus::Open)->first();
    }
}
