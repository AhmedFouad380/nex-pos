<?php

use App\Domain\CashManagement\Actions\CloseCashSession;
use App\Domain\CashManagement\Services\BranchCash;
use App\Domain\CashManagement\Services\CashSessionSummary;
use App\Domain\Finance\Actions\RecordJournalEntry;
use App\Domain\Finance\Models\Account;
use App\Domain\Finance\Models\Payment;
use App\Domain\Foundation\Models\Location;
use App\Domain\Payroll\Actions\ApprovePayroll;
use App\Domain\Payroll\Actions\GeneratePayroll;
use App\Domain\Payroll\Actions\PayPayroll;
use App\Filament\Admin\Resources\CashHandovers\Pages\ReceiveBranchCash as ReceiveBranchCashPage;
use App\Filament\Admin\Resources\PaymentVouchers\Pages\ListPaymentVouchers;
use App\Filament\Admin\Resources\PayrollRuns\Pages\ViewPayrollRun;
use App\Filament\Admin\Resources\ReceiptVouchers\Pages\ListReceiptVouchers;
use App\Filament\Admin\Resources\Treasuries\Pages\ManageTreasuries;
use App\Filament\Admin\Resources\Treasuries\TreasuryResource;
use App\Models\User;
use App\Support\DomainException;
use Filament\Facades\Filament;

use function Pest\Livewire\livewire;

/**
 * درج الفرع apart from خزنة الفرع: the shifts post to the drawer; the box only gets the branch's cash when the
 * accountant receives the shifts, and the admin pages pay from it — never touching an open shift.
 */
beforeEach(function () {
    seedBaseData();
    $this->actingAs(User::query()->firstOrFail());
    Filament::setCurrentPanel('admin');
    $this->location = Location::query()->firstOrFail();
    $this->cash = app(BranchCash::class);
    $this->drawer = $this->cash->boxFor($this->location->id);
    $this->safe = TreasuryResource::createBox(['name' => 'خزنة الفرع', 'sub_type' => 'cash', 'safe_location_id' => $this->location->id]);
    $this->balance = fn (int $box) => (float) (string) $this->cash->balances([$box])[$box];
    $this->voucher = fn (array $data) => ['location_id' => $this->location->id, 'payment_method_id' => cashMethodId(),
        'paid_at' => now()->toDateTimeString(), ...$data];
});

it('keeps the shifts in the drawer: the box gets their cash only when the accountant receives them', function () {
    expect($this->cash->safeFor($this->location->id))->toBe($this->safe->id);
    livewire(ManageTreasuries::class)->assertSee('خزنة الفرع')->assertSee($this->location->name); // the box of the branch

    $tea = makeVariation([], ['sell_price' => 10, 'sell_price_inc_tax' => 10]);
    makePurchase(makeSupplier(), [[$tea, 20, 6]]);
    $shift = openSession();
    sell([[$tea, 10]], [cash(100)], ['cashSessionId' => $shift->id]);
    expect(($this->balance)($this->drawer))->toEqual(100.0)->and(($this->balance)($this->safe->id))->toEqual(0.0);
    app(CloseCashSession::class)->handle($shift, 100);

    // the receipt goes into the branch box by itself
    $receive = livewire(ReceiveBranchCashPage::class, ['location' => $this->location->id])->mountAction('receive');
    expect((int) $receive->get('mountedActions.0.data.to_account_id'))->toBe($this->safe->id);
    $receive->fillForm(['amount' => 100, 'kept_float' => 0])->callMountedAction()->assertHasNoActionErrors();
    expect(($this->balance)($this->drawer))->toEqual(0.0)->and(($this->balance)($this->safe->id))->toEqual(100.0);
});

it('pays and takes on the admin pages from the branch box, never touching the open shift', function () {
    $tea = makeVariation([], ['sell_price' => 10, 'sell_price_inc_tax' => 10]);
    makePurchase(makeSupplier(), [[$tea, 20, 6]]);
    $shift = openSession();
    sell([[$tea, 5]], [cash(50)], ['cashSessionId' => $shift->id]);
    $expected = fn () => (float) (string) app(CashSessionSummary::class)->expectedCash($shift->refresh());

    livewire(ListReceiptVouchers::class)
        ->callAction('newVoucher', ($this->voucher)(['party' => 'customer', 'contact_id' => makeCustomer()->id, 'amount' => 300]))
        ->assertHasNoActionErrors();
    livewire(ListPaymentVouchers::class)
        ->callAction('newVoucher', ($this->voucher)(['party' => 'supplier', 'contact_id' => makeSupplier()->id, 'amount' => 120]))
        ->assertHasNoActionErrors();

    $vouchers = Payment::query()->whereNull('cash_session_id')->get();
    expect($vouchers)->toHaveCount(2)
        ->and($vouchers->pluck('account_id')->unique()->all())->toBe([$this->safe->id])
        ->and(($this->balance)($this->safe->id))->toEqual(180.0)
        ->and($expected())->toEqual(50.0) // the drawer only has the sale
        ->and(($this->balance)($this->drawer))->toEqual(50.0);
});

it('pays salaries from the branch box', function () {
    makeEmployee('3000');
    fundBox(5000); // into the drawer: it is not where salaries come from
    $run = app(GeneratePayroll::class)->handle(now(), $this->location->id);
    app(ApprovePayroll::class)->handle($run);

    $page = livewire(ViewPayrollRun::class, ['record' => $run->id])->mountAction('pay');
    expect((int) $page->get('mountedActions.0.data.account_id'))->toBe($this->safe->id);
    expect(fn () => app(PayPayroll::class)->handle($run, cashMethodId()))->toThrow(DomainException::class, 'خزنة الفرع');

    app(RecordJournalEntry::class)->handle(now()->subDay(), 'تمويل', [
        ['account_id' => $this->safe->id, 'debit' => 3000], ['account_id' => Account::query()->where('sub_type', 'capital')->value('id'), 'credit' => 3000],
    ]);
    app(PayPayroll::class)->handle($run, cashMethodId());
    expect(($this->balance)($this->safe->id))->toEqual(0.0)->and(($this->balance)($this->drawer))->toEqual(5000.0);
});

it('never makes one account both the drawer and the box of a branch', function () {
    $drawer = Account::query()->findOrFail($this->drawer);
    expect(fn () => $this->cash->assignSafe($drawer, $this->location->id))->toThrow(DomainException::class)
        ->and(fn () => $this->cash->assign($this->safe, $this->location->id))->toThrow(DomainException::class);
});

it('keeps the old way for a branch without a box of its own', function () {
    Location::query()->whereKey($this->location->id)->update(['safe_account_id' => null]);
    livewire(ListReceiptVouchers::class)
        ->callAction('newVoucher', ($this->voucher)(['party' => 'customer', 'contact_id' => makeCustomer()->id, 'amount' => 30]));
    expect(Payment::query()->sole()->account_id)->toBe($this->drawer);
});
