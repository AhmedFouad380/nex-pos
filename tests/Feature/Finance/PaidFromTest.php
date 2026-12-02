<?php

use App\Domain\CashManagement\Actions\CloseCashSession;
use App\Domain\CashManagement\Services\BranchCash;
use App\Domain\CashManagement\Services\CashSessionSummary;
use App\Domain\Finance\Actions\CreateExpense;
use App\Domain\Finance\Models\Payment;
use App\Domain\Foundation\Models\Location;
use App\Domain\Payroll\Actions\GiveAdvance;
use App\Domain\Sales\Actions\CreateSaleReturn;
use App\Filament\Admin\Resources\PaymentVouchers\Pages\ListPaymentVouchers;
use App\Filament\Admin\Resources\Purchases\Pages\ViewPurchase;
use App\Filament\Admin\Resources\Suppliers\Pages\ViewSupplier;
use App\Filament\Admin\Resources\Treasuries\TreasuryResource;
use App\Models\User;
use App\Support\DomainException;
use Filament\Facades\Filament;

use function Pest\Livewire\livewire;

/** الدفع من: with a shift open at the branch, a payment comes out of its drawer (the shift follows) or out of a box. */
beforeEach(function () {
    seedBaseData();
    $this->actingAs(User::query()->firstOrFail());
    Filament::setCurrentPanel('admin');
    $this->location = Location::query()->firstOrFail();
    $this->drawer = app(BranchCash::class)->boxFor($this->location->id);
    $tea = makeVariation([], ['sell_price' => 10, 'sell_price_inc_tax' => 10]);
    $this->purchase = makePurchase(makeSupplier(), [[$tea, 100, 6]]); // 600 due
    $this->shift = openSession(null, 1000);
    $this->expected = fn () => (float) (string) app(CashSessionSummary::class)->expectedCash($this->shift->refresh());
    $this->pay = fn (array $data) => livewire(ViewPurchase::class, ['record' => $this->purchase->id])->mountAction('addPayment')
        ->fillForm(['amount' => 100, 'payment_method_id' => cashMethodId(), 'paid_at' => now()->toDateTimeString(), ...$data], 'mountedActionSchema0')
        ->callMountedAction();
});

it('pays a purchase out of the open shift: the drawer and the shift follow', function () {
    livewire(ViewPurchase::class, ['record' => $this->purchase->id])->mountAction('addPayment')
        ->assertSchemaStateSet(['source' => 'shift'], 'mountedActionSchema0');
    ($this->pay)(['source' => 'shift'])->assertHasNoActionErrors();

    $payment = Payment::query()->sole();
    expect($payment->account_id)->toBe($this->drawer)->and($payment->cash_session_id)->toBe($this->shift->id)
        ->and(($this->expected)())->toEqual(900.0);
});

it('pays a purchase out of a box, leaving the open shift alone', function () {
    $safe = TreasuryResource::createBox(['name' => 'خزنة المحاسب', 'sub_type' => 'cash']);
    ($this->pay)(['source' => 'box', 'account_id' => null])->assertHasActionErrors(['account_id']); // a box must be named
    ($this->pay)(['source' => 'box', 'account_id' => $this->drawer])->assertHasActionErrors(['account_id']); // and not the shift's drawer

    ($this->pay)(['source' => 'box', 'account_id' => $safe->id]); // an empty box pays nothing
    expect(Payment::query()->count())->toBe(0);

    fillBox($safe->id, 100);
    ($this->pay)(['source' => 'box', 'account_id' => $safe->id])->assertHasNoActionErrors();
    $payment = Payment::query()->sole();
    expect($payment->account_id)->toBe($safe->id)->and($payment->cash_session_id)->toBeNull()
        ->and(($this->expected)())->toEqual(1000.0);
});

it('starts from the open shift even when the branch has a box of its own', function () {
    TreasuryResource::createBox(['name' => 'خزنة الفرع', 'sub_type' => 'cash', 'safe_location_id' => $this->location->id]);
    livewire(ViewPurchase::class, ['record' => $this->purchase->id])->mountAction('addPayment')
        ->assertSchemaStateSet(['source' => 'shift'], 'mountedActionSchema0')
        ->fillForm(['amount' => 100, 'paid_at' => now()->toDateTimeString()], 'mountedActionSchema0')->callMountedAction()->assertHasNoActionErrors();
    $payment = Payment::query()->sole();
    expect($payment->account_id)->toBe($this->drawer)->and($payment->cash_session_id)->toBe($this->shift->id)->and(($this->expected)())->toEqual(900.0);
});

it('charges what a cashier spends to the open shift, and refuses them with none: never the branch box', function () {
    $this->artisan('cash:shift-accounts')->assertSuccessful();
    $safe = TreasuryResource::createBox(['name' => 'خزنة الفرع', 'sub_type' => 'cash', 'safe_location_id' => $this->location->id]);
    fillBox($safe->id, 5000);
    $tea = makeVariation([], ['sell_price' => 10, 'sell_price_inc_tax' => 10]);
    makePurchase(makeSupplier(), [[$tea, 10, 6]]);
    $sale = sell([[$tea, 2]], [cash(20)], ['cashSessionId' => $this->shift->id]);
    $employee = makeEmployee('3000');
    $spend = [
        fn () => app(CreateExpense::class)->handle(['location_id' => $this->location->id, 'amount' => 20], ['payment_method_id' => cashMethodId()]),
        fn () => app(GiveAdvance::class)->handle(['contact_id' => $employee->id, 'location_id' => $this->location->id, 'amount' => 30,
            'payment_method_id' => cashMethodId(), 'advance_date' => now()]),
        fn () => app(CreateSaleReturn::class)->handle($sale, [['sale_item_id' => $sale->items()->value('id'), 'qty' => 1]], cashMethodId(), reason: 'عيب'),
    ];
    $cashier = User::factory()->create();
    $cashier->assignRole('cashier');
    $cashier->locations()->attach($this->location->id);
    $this->actingAs($cashier);

    foreach ($spend as $pay) {
        $pay();
    }
    $out = Payment::query()->where('direction', 'out')->get();
    expect($out)->toHaveCount(3)->and($out->pluck('cash_session_id')->unique()->all())->toBe([$this->shift->id])
        ->and($out->pluck('account_id')->unique()->all())->toBe([app(BranchCash::class)->boxFor($this->location->id)]);

    app(CloseCashSession::class)->handle($this->shift->refresh(), 960);
    expect($spend[0])->toThrow(DomainException::class, 'لا توجد وردية مفتوحة اليوم')->and(Payment::query()->where('direction', 'out')->count())->toBe(3);
});

it('offers a cashier the open shift only, no box', function () {
    $cashier = User::factory()->create();
    $cashier->assignRole('cashier');
    $cashier->givePermissionTo(['admin.access', 'payments.create', 'purchases.view', 'vouchers.payment', 'payments.view']);
    $cashier->locations()->attach($this->location->id);
    $this->actingAs($cashier);
    expect($cashier->can('cash_register.view_expected'))->toBeFalse();
    livewire(ListPaymentVouchers::class)->mountAction('newVoucher')
        ->assertSchemaComponentExists('source', 'mountedActionSchema0', fn ($field) => array_keys($field->getOptions()) === ['shift']);
});

it('asks the branch when paying from the supplier page, so the open shift there follows', function () {
    $supplier = $this->purchase->supplier;
    livewire(ViewSupplier::class, ['record' => $supplier->id])->mountAction('paymentIn')
        ->assertSchemaStateSet(['location_id' => $this->location->id, 'source' => 'shift'], 'mountedActionSchema0')
        ->fillForm(['amount' => 150, 'payment_method_id' => cashMethodId(), 'paid_at' => now()->toDateTimeString(), 'auto_allocate' => true], 'mountedActionSchema0')
        ->callMountedAction()->assertHasNoActionErrors();

    $payment = Payment::query()->sole();
    expect($payment->location_id)->toBe($this->location->id)->and($payment->account_id)->toBe($this->drawer)
        ->and($payment->cash_session_id)->toBe($this->shift->id)->and(($this->expected)())->toEqual(850.0);
});
