<?php

use App\Domain\CashManagement\Actions\AddShiftOperation;
use App\Domain\CashManagement\Actions\AdjustBoxToCount;
use App\Domain\CashManagement\Actions\CloseCashSession;
use App\Domain\CashManagement\Actions\EditShiftAmounts;
use App\Domain\CashManagement\Actions\OpenCashSession;
use App\Domain\CashManagement\Actions\ReceiveBranchCash;
use App\Domain\CashManagement\Models\CashHandover;
use App\Domain\CashManagement\Services\BranchCash;
use App\Domain\CashManagement\Services\BranchDrawer;
use App\Domain\CashManagement\Services\CashSessionSummary;
use App\Domain\Finance\Models\Account;
use App\Domain\Finance\Models\AccountTransfer;
use App\Domain\Finance\Models\Payment;
use App\Domain\Foundation\Models\Location;
use App\Filament\Admin\Pages\Reports\DailyCashClosePage;
use App\Filament\Admin\Resources\AccountTransfers\Pages\ManageAccountTransfers;
use App\Filament\Admin\Resources\CashHandovers\Pages\ReceiveBranchCash as ReceiveBranchCashPage;
use App\Filament\Admin\Resources\CashHandovers\Pages\ViewCashHandover;
use App\Filament\Admin\Resources\CashSessions\Pages\ListCashSessions;
use App\Filament\Admin\Resources\CashSessions\Pages\ViewCashSession;
use App\Filament\Admin\Resources\PaymentVouchers\Pages\ListPaymentVouchers;
use App\Filament\Admin\Resources\Treasuries\Pages\ManageTreasuries;
use App\Filament\Admin\Resources\Treasuries\Pages\TreasuryStatement;
use App\Filament\Admin\Resources\Treasuries\TreasuryResource;
use App\Filament\Admin\Support\PaymentActions;
use App\Filament\Admin\Widgets\BranchCashBalances;
use App\Filament\Support\AccountOptions;
use App\Models\User;
use App\Support\DomainException;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;

use function Pest\Livewire\livewire;

beforeEach(function () {
    seedBaseData();
    $this->actingAs(User::query()->firstOrFail());
    Filament::setCurrentPanel('admin');
    $this->location = Location::query()->firstOrFail();
    $this->cash = app(BranchCash::class);
    $this->branchBox = Account::query()->findOrFail($this->cash->boxFor($this->location->id));
    $this->balance = fn (Account $box) => (float) (string) $this->cash->balances([$box->id])[$box->id];

    // a shift that sold 100 in cash and closed with 100 counted
    $tea = makeVariation([], ['sell_price' => 10, 'sell_price_inc_tax' => 10]);
    makePurchase(makeSupplier(), [[$tea, 20, 6]]);
    $this->session = openSession();
    sell([[$tea, 10]], [['payment_method_id' => cashMethodId(), 'amount' => 100]], ['cashSessionId' => $this->session->id]);
    $this->session = app(CloseCashSession::class)->handle($this->session, 100);
    $this->main = TreasuryResource::createBox(['name' => 'الخزينة الرئيسية', 'sub_type' => 'cash']);
});

it('adds a box of its own with the next code under the other boxes', function () {
    expect($this->main->parent_id)->toBe($this->branchBox->parent_id)
        ->and($this->main->is_postable)->toBeTrue()
        ->and($this->cash->branchesByBox())->not->toHaveKey($this->main->id);

    livewire(ManageTreasuries::class)->assertOk()->assertCanSeeTableRecords([$this->main, $this->branchBox]);
});

it('chains the drawer: the next shift opens with what the last one counted, and a cashier who finds otherwise only leaves a note', function () {
    $next = openSession();
    expect((float) $next->opening_float)->toBe(100.0)->and($next->previous_session_id)->toBe($this->session->id);
    app(CloseCashSession::class)->handle($next, 100);

    $cashier = User::factory()->create();
    $cashier->assignRole('cashier');
    $third = app(OpenCashSession::class)->handle($this->session->cashRegister, $cashier, 999, found: 90);
    expect((float) $third->opening_float)->toBe(100.0)->and((float) $third->found_cash)->toBe(90.0)
        ->and(DB::table('notifications')->count())->toBeGreaterThan(0);
    livewire(ViewCashSession::class, ['record' => $third->id])->assertSee('وُجد عند الفتح')->assertSee('90.00');
});

it('receives every closed shift of a branch at once: the drawer holds the last count, with the totals and shortages', function () {
    $tea = makeVariation([], ['sell_price' => 10, 'sell_price_inc_tax' => 10]);
    makePurchase(makeSupplier(), [[$tea, 20, 6]]);
    $second = openSession(); // opens with 100
    sell([[$tea, 5]], [['payment_method_id' => cashMethodId(), 'amount' => 50]], ['cashSessionId' => $second->id]);
    app(CloseCashSession::class)->handle($second, 140); // expected 150: 10 short
    $before = ($this->balance)($this->branchBox);

    livewire(ReceiveBranchCashPage::class, ['location' => $this->location->id])->assertOk()
        ->assertSee('إجمالي العجز')->assertSee('-10.00')->assertSee('140.00')
        ->callAction('receive', ['amount' => 120, 'kept_float' => 20, 'to_account_id' => $this->main->id])->assertHasNoActionErrors();

    $handover = CashHandover::query()->sole();
    expect((float) $handover->drawer_cash)->toBe(140.0)->and((float) $handover->shortfall())->toBe(0.0)
        ->and($handover->sessions()->count())->toBe(2)
        ->and($this->session->refresh()->awaitsReceipt())->toBeFalse()
        ->and(($this->balance)($this->branchBox))->toBe($before - 120)
        ->and(($this->balance)($this->main))->toBe(120.0)
        ->and((float) openSession()->opening_float)->toBe(20.0); // the float stayed for the next shift

    livewire(ViewCashHandover::class, ['record' => $handover->id])->assertOk()->assertSee('120.00')->assertSee('-10.00');
    livewire(TreasuryStatement::class, ['record' => $this->main->id])->assertOk()->assertSee('استلام نقدية وردية');
    // a shift opened after it: too late to cancel
    expect(fn () => app(ReceiveBranchCash::class)->cancel($handover))->toThrow(DomainException::class);
});

it('takes cash out of a shift still open, which goes on with the rest, and can undo it while open', function () {
    $open = openSession(); // 100 handed over
    app(ReceiveBranchCash::class)->handle($this->location->id, 80, $this->main->id);
    $handover = CashHandover::query()->sole();
    $expected = fn () => (float) app(CashSessionSummary::class)->summarize($open->refresh())['expected_cash'];

    expect($handover->cash_session_id)->toBe($open->id)->and($expected())->toBe(20.0)
        ->and($this->session->refresh()->cash_handover_id)->toBe($handover->id);
    expect(fn () => app(ReceiveBranchCash::class)->handle($this->location->id, 30, $this->main->id))->toThrow(DomainException::class, '20.00');
    livewire(ViewCashSession::class, ['record' => $open->id])->assertSee('تسليم للمحاسب');

    livewire(ViewCashHandover::class, ['record' => $handover->id])->callAction('cancel')->assertHasNoActionErrors();
    expect($expected())->toBe(100.0)->and($this->session->refresh()->awaitsReceipt())->toBeTrue()
        ->and(AccountTransfer::query()->sole()->voided_at)->not->toBeNull();
});

it('refuses to take more than the drawer holds', function () {
    expect(fn () => app(ReceiveBranchCash::class)->handle($this->location->id, 90, $this->main->id, 20))
        ->toThrow(DomainException::class, '100.00');
});

it('opens a box to the users linked to it only; a box nobody is linked to stays open to everyone', function () {
    $accountant = User::factory()->create(['name' => 'المحاسب']);
    $accountant->givePermissionTo(['admin.access', 'cash_register.close_others', 'account_transfers.manage', 'vouchers.payment', 'payments.view', 'locations.access_all']);
    $other = User::factory()->create(['name' => 'محاسب آخر']);

    livewire(ManageTreasuries::class)
        ->callTableAction('edit', $this->main, ['name' => $this->main->name, 'is_active' => true, 'user_ids' => [$accountant->id]])
        ->assertHasNoTableActionErrors();
    $theirs = TreasuryResource::createBox(['name' => 'عهدة المحاسب الآخر', 'sub_type' => 'cash', 'user_ids' => [$other->id]]);
    expect($this->main->users()->pluck('users.id')->all())->toBe([$accountant->id])
        ->and($theirs->users()->pluck('users.id')->all())->toBe([$other->id]);
    livewire(ManageTreasuries::class)->assertSee('المحاسب')->assertSee('الكل');

    $this->actingAs($accountant);
    $usable = collect(AccountOptions::usableMoney())->flatMap(fn (array $group) => array_keys($group))->all();
    expect($usable)->toContain($this->main->id, $this->branchBox->id)->not->toContain($theirs->id);

    // a box that isn't theirs can't be picked, on a transfer or a voucher; the server side falls back to the branch box
    livewire(ManageAccountTransfers::class)
        ->callAction('create', ['from_account_id' => $theirs->id, 'to_account_id' => $this->main->id, 'amount' => 10, 'transferred_at' => now()->toDateTimeString()])
        ->assertHasActionErrors(['from_account_id']);
    $before = Payment::query()->count();
    livewire(ListPaymentVouchers::class)
        ->callAction('newVoucher', ['party' => 'supplier', 'contact_id' => makeSupplier()->id, 'location_id' => $this->location->id,
            'payment_method_id' => cashMethodId(), 'account_id' => $theirs->id, 'amount' => 5, 'paid_at' => now()->toDateTimeString()])
        ->assertHasActionErrors(['account_id']);
    expect(Payment::query()->count())->toBe($before)
        ->and(PaymentActions::chosenBox(['account_id' => $theirs->id]))->toBeNull();

    fillBox($this->main->id, 5);
    livewire(ListPaymentVouchers::class)
        ->callAction('newVoucher', ['party' => 'supplier', 'contact_id' => makeSupplier()->id, 'location_id' => $this->location->id,
            'payment_method_id' => cashMethodId(), 'account_id' => $this->main->id, 'amount' => 5, 'paid_at' => now()->toDateTimeString()]);
    expect(Payment::query()->latest('id')->first()->account_id)->toBe($this->main->id);
});

it('keeps an inactive box on the list, marked, and out of every picker', function () {
    livewire(ManageTreasuries::class)
        ->callTableAction('edit', $this->main, ['name' => $this->main->name, 'is_active' => false, 'user_ids' => []])
        ->assertHasNoTableActionErrors();

    livewire(ManageTreasuries::class)->assertCanSeeTableRecords([$this->main, $this->branchBox])->assertSee('غير نشط');
    $ids = fn (array $options) => collect($options)->flatMap(fn (array $group) => array_keys($group))->all();
    expect($ids(AccountOptions::usableMoney()))->not->toContain($this->main->id)->toContain($this->branchBox->id)
        ->and($ids(AccountOptions::money()))->not->toContain($this->main->id);
});

it('makes a new box the cash box of a branch; with a shift open there, once it closes', function () {
    $open = openSession();
    $box = TreasuryResource::createBox(['name' => 'خزنة الفرع الجديدة', 'sub_type' => 'cash', 'location_id' => $this->location->id]);
    expect($this->cash->boxFor($this->location->id))->toBe($this->branchBox->id)
        ->and($this->cash->nextBoxes())->toBe([$box->id => [$this->location->id]]);
    livewire(ManageTreasuries::class)->searchTable('خزنة الفرع الجديدة')->assertCanSeeTableRecords([$box]);

    app(CloseCashSession::class)->handle($open, 0);
    expect($this->cash->boxFor($this->location->id))->toBe($box->id)
        ->and($this->cash->nextBoxes())->toBe([]);

    expect($this->cash->assign($this->main, $this->location->id))->toBeTrue()
        ->and($this->cash->boxFor($this->location->id))->toBe($this->main->id);
});

it('never waits for the receipt of a shift copied from the old system, and takes a shift that counted nothing', function () {
    DB::table('legacy_id_map')->insert(['legacy_table' => 'POSTransactions', 'legacy_key' => '1|1|1', 'new_type' => 'cash_session', 'new_id' => $this->session->id]);
    expect($this->session->refresh()->awaitsReceipt())->toBeFalse();
    livewire(ListCashSessions::class)->filterTable('awaiting_receipt')->assertCanNotSeeTableRecords([$this->session]);

    $empty = app(CloseCashSession::class)->handle(openSession(), 0); // nothing carried from an imported shift
    expect((float) $empty->opening_float)->toBe(0.0);
    $handover = app(ReceiveBranchCash::class)->handle($this->location->id, 0, null);
    expect($empty->refresh()->cash_handover_id)->toBe($handover->id)->and($handover->account_transfer_id)->toBeNull();
});

it('brings a box to what was counted, the difference on a chosen account', function () {
    $book = ($this->balance)($this->branchBox);
    $settlement = Account::query()->where('is_postable', true)->whereNull('sub_type')->where('type', 'equity')->value('id')
        ?? Account::query()->where('sub_type', 'capital')->value('id');

    app(AdjustBoxToCount::class)->handle($this->branchBox, $book - 30, (int) $settlement, now());
    expect(($this->balance)($this->branchBox))->toBe($book - 30)
        ->and(app(AdjustBoxToCount::class)->handle($this->branchBox, $book - 30, (int) $settlement, now()))->toBeNull();

    openSession();
    expect(fn () => app(AdjustBoxToCount::class)->handle($this->branchBox, 0, (int) $settlement, now()))->toThrow(DomainException::class);
});

it('shows each branch cash on the dashboard and the day close report', function () {
    livewire(BranchCashBalances::class)->assertOk()->assertSee($this->location->name)->assertSee($this->branchBox->name)->assertSee('في الدرج 100.00');

    livewire(DailyCashClosePage::class)->assertOk()->assertSee('بانتظار الاستلام')->assertSee('100.00');
});

it('lets a manager correct the opening and counted cash of a shift, logged with the reason', function () {
    // closed: expected was 100 (no opening cash + 100 sales); 50 was in the drawer at the start, 140 counted
    livewire(ViewCashSession::class, ['record' => $this->session->id])
        ->mountAction('editAmounts')->setActionData(['opening_float' => 50])->assertActionDataSet(['expected' => 150])
        ->setActionData(['counted' => 140, 'reason' => 'الافتتاحية اتكتبت غلط'])->callMountedAction()
        ->assertHasNoActionErrors()->assertSee('الافتتاحية اتكتبت غلط');

    $session = $this->session->refresh();
    expect((float) $session->opening_float)->toBe(50.0)->and((float) $session->expected_cash)->toBe(150.0)
        ->and((float) $session->counted_cash)->toBe(140.0)->and((float) $session->difference)->toBe(-10.0);
    $shortage = DB::table('journal_entries')->where('source_type', 'cash_session')->where('source_id', $session->id)->value('id');
    expect((float) DB::table('journal_lines')->where('journal_entry_id', $shortage)->sum('debit'))->toBe(10.0);

    $log = Activity::query()->where('subject_type', 'cash_session')->where('subject_id', $session->id)->latest('id')->first();
    expect($log->causer_id)->toBe(auth()->id())
        ->and($log->attribute_changes['old']['opening_float'] ?? null)->toBe('0.0000')->and($log->attribute_changes['attributes']['opening_float'] ?? null)->toBe('50.0000');

    // the expected can also be set by hand
    app(EditShiftAmounts::class)->handle($session, 50, 140, 'سند على وردية تانية', 145);
    expect((float) $session->refresh()->expected_cash)->toBe(145.0)->and((float) $session->difference)->toBe(-5.0);

    // an open shift: only the opening cash, the expected follows live
    $open = openSession();
    app(EditShiftAmounts::class)->handle($open, 200, null, 'فكة');
    expect((float) app(CashSessionSummary::class)->summarize($open->refresh())['expected_cash'])->toBe(200.0);

    app(ReceiveBranchCash::class)->handle($this->location->id, 100, $this->main->id); // out of the open shift
    expect($session->refresh()->cash_handover_id)->not->toBeNull();
    expect(fn () => app(EditShiftAmounts::class)->handle($session->refresh(), 0, 100, 'x'))
        ->toThrow(DomainException::class, 'ألغِ الاستلام');
});

it('takes on a shift a customer found by searching, past the first names listed', function () {
    foreach (range(1, 55) as $i) {
        makeCustomer(['name' => 'أ عميل '.$i]);
    }
    $late = makeCustomer(['name' => 'ي آخر عميل']);
    livewire(ViewCashSession::class, ['record' => $this->session->id])
        ->callAction('addOperation', ['kind' => 'receipt', 'party' => 'customer', 'contact_id' => $late->id, 'amount' => 5,
            'at' => $this->session->closed_at->toDateTimeString()])
        ->assertHasNoActionErrors();
    expect(Payment::query()->where('contact_id', $late->id)->sole()->cash_session_id)->toBe($this->session->id);
});

it('adds a forgotten operation to a shift: on a closed one the expected and the shortage follow', function () {
    $supplier = makeSupplier();
    // closed: expected 100, counted 100 — a 30 voucher was paid out and forgotten
    livewire(ViewCashSession::class, ['record' => $this->session->id])
        ->callAction('addOperation', ['kind' => 'payment', 'party' => 'supplier', 'contact_id' => $supplier->id, 'amount' => 30,
            'at' => $this->session->closed_at->toDateTimeString(), 'note' => 'نسي يسجله'])
        ->assertHasNoActionErrors()->assertSee('سند صرف')->assertSee('أضاف');

    $session = $this->session->refresh();
    $payment = Payment::query()->where('contact_id', $supplier->id)->sole();
    expect($payment->cash_session_id)->toBe($session->id)
        ->and((float) $session->expected_cash)->toBe(70.0)->and((float) $session->difference)->toBe(30.0);

    // an expense and an advance as well; an open shift just gets them (its expected is live)
    $open = openSession(); // opens with 100
    app(AddShiftOperation::class)->handle($open, 'expense', ['amount' => 15]);
    app(AddShiftOperation::class)->handle($open, 'advance', ['amount' => 20, 'contact_id' => makeEmployee('3000')->id]);
    expect((float) app(CashSessionSummary::class)->summarize($open->refresh())['expected_cash'])->toBe(65.0);

    // a voucher to / from an employee: it moves their account
    $employee = makeEmployee('3000');
    livewire(ViewCashSession::class, ['record' => $open->id])
        ->callAction('addOperation', ['kind' => 'receipt', 'party' => 'employee', 'contact_id' => $employee->id, 'amount' => 40, 'at' => now()->toDateTimeString()])
        ->assertHasNoActionErrors();
    expect((float) $employee->refresh()->balance)->toBe(-40.0)
        ->and((float) app(CashSessionSummary::class)->summarize($open->refresh())['expected_cash'])->toBe(105.0);

    // once received: no more
    app(ReceiveBranchCash::class)->handle($this->location->id, 0, null);
    expect(fn () => app(AddShiftOperation::class)->handle($session->refresh(), 'expense', ['amount' => 5]))
        ->toThrow(DomainException::class);
});

it('filters the shifts by branch and by cashier', function () {
    $other = Location::query()->create(['name' => 'فرع تاني', 'code' => 'B2']);
    $cashier = User::factory()->create();
    $there = app(OpenCashSession::class)->handle(app(BranchDrawer::class)->for($other->id), $cashier, 0);

    livewire(ListCashSessions::class)->filterTable('location', [$other->id])
        ->assertCanSeeTableRecords([$there])->assertCanNotSeeTableRecords([$this->session]);
    livewire(ListCashSessions::class)->filterTable('user_id', [$this->session->user_id])
        ->assertCanSeeTableRecords([$this->session])->assertCanNotSeeTableRecords([$there]);
});
