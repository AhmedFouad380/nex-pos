<?php

namespace App\Domain\CashManagement\Services;

use App\Domain\CashManagement\Enums\CashSessionStatus;
use App\Domain\CashManagement\Models\CashRegister;
use App\Domain\CashManagement\Models\CashSession;
use App\Domain\Finance\Enums\AccountSubType;
use App\Domain\Finance\Enums\AccountType;
use App\Domain\Finance\Enums\PaymentMethodType;
use App\Domain\Finance\Models\Account;
use App\Domain\Finance\Models\PaymentMethod;
use App\Domain\Foundation\Models\Location;
use App\Support\Decimal;
use App\Support\DomainException;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/**
 * درج الفرع: the cash account a branch's drawer (its shifts) posts to (its cash method's account at that branch, else
 * the method's own), and خزنة الفرع: the box apart from the drawer that the accountant receives the shifts into and
 * the admin pages pay from. Which branches use which box, and the book balance of boxes.
 */
final class BranchCash
{
    public function cashMethod(): ?PaymentMethod
    {
        return PaymentMethod::query()->where('type', PaymentMethodType::Cash)->orderBy('sort')->orderBy('id')->first();
    }

    /** The box a branch's cash goes to. */
    public function boxFor(int $locationId): ?int
    {
        $method = $this->cashMethod();
        if ($method === null) {
            return null;
        }
        $id = DB::table('location_payment_method')->where('location_id', $locationId)->where('payment_method_id', $method->id)->value('account_id')
            ?? $method->account_id;

        return $id === null ? null : (int) $id;
    }

    /**
     * Gives the branch its own نقدية ورديات account (never a box): the account its shifts post to now becomes one —
     * renamed, switched on — unless other branches share it, in which case a new one is made (only with no shift open,
     * so a shift's cash stays on one account). Any pending switch of the drawer is dropped. Returns the account, or null
     * when it had to wait for the open shift.
     */
    public function makeShiftAccount(Location $location): ?Account
    {
        $current = $this->boxFor($location->id);
        $account = $current ? Account::query()->find($current) : null;
        $name = __('Shift cash of :branch', ['branch' => $location->name]);
        CashRegister::query()->where('location_id', $location->id)->update(['next_cash_account_id' => null]);
        if ($account?->sub_type === AccountSubType::ShiftCash) {
            return $account;
        }
        $shared = $account && (count($this->branchesByBox()[$account->id] ?? []) > 1 || $account->id === $this->cashMethod()?->account_id);
        if ($account && ! $shared) {
            $account->update(['sub_type' => AccountSubType::ShiftCash, 'name' => $name, 'is_active' => true]);
            Location::query()->where('safe_account_id', $account->id)->update(['safe_account_id' => null]);

            return $account;
        }
        if ($this->openShift($location->id)) {
            return null;
        }
        $sibling = Account::query()->where('sub_type', AccountSubType::ShiftCash)->value('parent_id') ?? $account?->parent_id;
        $codes = Account::query()->where('parent_id', $sibling)->pluck('code')->filter(fn ($c) => ctype_digit((string) $c));
        $parent = $sibling ? Account::query()->find($sibling) : null;
        $new = Account::query()->create([
            'parent_id' => $sibling, 'name' => $name, 'type' => AccountType::Asset, 'sub_type' => AccountSubType::ShiftCash,
            'code' => $codes->isNotEmpty() ? (string) ($codes->map(fn ($c) => (int) $c)->max() + 1) : ($parent ? $parent->code.'0001' : 'SHIFT-'.$location->id),
            'is_postable' => true, 'is_active' => true, 'is_system' => false,
        ]);
        $this->assign($new, $location->id);

        return $new;
    }

    /** خزنة الفرع: the branch's box apart from its drawer, when one is set and active. */
    public function safeFor(?int $locationId): ?int
    {
        if ($locationId === null) {
            return null;
        }
        $id = Location::query()->whereKey($locationId)->value('safe_account_id');

        return $id && Account::query()->whereKey($id)->where('is_active', true)->exists() ? (int) $id : null;
    }

    /** @return array<int, list<int>> box account id => the branches it is the خزنة of */
    public function safesByAccount(): array
    {
        $map = [];
        foreach (Location::query()->whereNotNull('safe_account_id')->orderBy('id')->get(['id', 'safe_account_id']) as $location) {
            $map[(int) $location->safe_account_id][] = (int) $location->id;
        }

        return $map;
    }

    /** Makes $account the خزنة of a branch: never a drawer's box (then the shifts' cash would sit in it). */
    public function assignSafe(Account $account, int $locationId): void
    {
        if (array_key_exists($account->id, $this->branchesByBox()) || array_key_exists($account->id, $this->nextBoxes())) {
            throw new DomainException(__('cash.errors.safe_is_drawer', ['box' => $account->name]));
        }
        Location::query()->whereKey($locationId)->update(['safe_account_id' => $account->id]);
    }

    /** @return array<int, list<int>> box account id => the branches whose cash goes to it */
    public function branchesByBox(): array
    {
        $map = [];
        foreach (Location::query()->orderBy('id')->pluck('id') as $locationId) {
            if ($box = $this->boxFor((int) $locationId)) {
                $map[$box][] = (int) $locationId;
            }
        }

        return $map;
    }

    /**
     * Makes $account the box of a branch. While a shift is open there it waits for that shift to close (the
     * shift's cash and its closing difference stay on one box): false is returned then.
     */
    public function assign(Account $account, int $locationId): bool
    {
        $method = $this->cashMethod() ?? throw new DomainException(__('cash.errors.no_cash_method'));
        if (array_key_exists($account->id, $this->safesByAccount())) {
            throw new DomainException(__('cash.errors.drawer_is_safe', ['box' => $account->name]));
        }
        if ($shift = $this->openShift($locationId)) {
            $shift->cashRegister->update(['next_cash_account_id' => $account->id]);

            return false;
        }
        DB::table('location_payment_method')->updateOrInsert(
            ['location_id' => $locationId, 'payment_method_id' => $method->id],
            ['account_id' => $account->id],
        );
        CashRegister::query()->where('location_id', $locationId)->update(['next_cash_account_id' => null]);

        return true;
    }

    /** Called when a shift closes: the box chosen meanwhile becomes the branch's box. */
    public function applyNextBox(CashRegister $register): void
    {
        $register->refresh();
        if ($register->next_cash_account_id !== null && $account = Account::query()->find($register->next_cash_account_id)) {
            $this->assign($account, $register->location_id);
        }
    }

    /** @return array<int, list<int>> box account id => branches that switch to it when their open shift closes */
    public function nextBoxes(): array
    {
        $map = [];
        foreach (CashRegister::query()->whereNotNull('next_cash_account_id')->get(['location_id', 'next_cash_account_id']) as $register) {
            $map[(int) $register->next_cash_account_id][] = (int) $register->location_id;
        }

        return $map;
    }

    /**
     * What the next shift of a branch opens with: the drawer as the last shift closed it — its counted cash, or the
     * float left by a receipt taken after it. Null for a branch without shifts in this system yet.
     *
     * @return array{amount: string, session: CashSession}|null
     */
    public function carryOver(int $locationId): ?array
    {
        $last = CashSession::query()->where('status', CashSessionStatus::Closed)->notImported()
            ->whereHas('cashRegister', fn ($query) => $query->where('location_id', $locationId))
            ->with(['user', 'handover'])->latest('closed_at')->latest('id')->first();
        if ($last === null) {
            return null;
        }
        $handover = $last->handover;
        $amount = $handover && $handover->voided_at === null && $handover->cash_session_id === null
            ? $handover->kept_float   // taken after this shift closed: the float stayed
            : $last->counted_cash;

        return ['amount' => Decimal::toDb($amount ?? 0), 'session' => $last];
    }

    /** What the branch drawer should hold now: the open shift's expected cash, else what the last shift left. */
    public function drawerNow(int $locationId): BigDecimal
    {
        if ($open = $this->openShift($locationId)) {
            return app(CashSessionSummary::class)->expectedCash($open);
        }

        return Decimal::of($this->carryOver($locationId)['amount'] ?? 0);
    }

    public function openShift(int $locationId): ?CashSession
    {
        return CashSession::query()->where('status', CashSessionStatus::Open)
            ->whereHas('cashRegister', fn ($query) => $query->where('location_id', $locationId))
            ->with(['user', 'cashRegister'])->latest('opened_at')->first();
    }

    /**
     * Book balance (debit − credit) of each account.
     *
     * @param  list<int>  $accountIds
     * @return array<int, BigDecimal>
     */
    public function balances(array $accountIds): array
    {
        $sums = DB::table('journal_lines')->whereIn('account_id', $accountIds)->groupBy('account_id')
            ->selectRaw('account_id, sum(debit) - sum(credit) as net')->pluck('net', 'account_id');

        return collect($accountIds)->mapWithKeys(fn (int $id) => [$id => Decimal::of((string) ($sums[$id] ?? '0'))])->all();
    }
}
