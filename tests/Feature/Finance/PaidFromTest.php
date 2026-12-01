<?php

use App\Domain\CashManagement\Services\BranchCash;
use App\Domain\CashManagement\Services\CashSessionSummary;
use App\Domain\Finance\Models\Payment;
use App\Domain\Foundation\Models\Location;
use App\Filament\Admin\Resources\Purchases\Pages\ViewPurchase;
use App\Filament\Admin\Resources\Suppliers\Pages\ViewSupplier;
use App\Filament\Admin\Resources\Treasuries\TreasuryResource;
use App\Models\User;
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

    ($this->pay)(['source' => 'box', 'account_id' => $safe->id])->assertHasNoActionErrors();
    $payment = Payment::query()->sole();
    expect($payment->account_id)->toBe($safe->id)->and($payment->cash_session_id)->toBeNull()
        ->and(($this->expected)())->toEqual(1000.0);
});

it('starts from the branch box when the branch has one', function () {
    $safe = TreasuryResource::createBox(['name' => 'خزنة الفرع', 'sub_type' => 'cash', 'safe_location_id' => $this->location->id]);
    livewire(ViewPurchase::class, ['record' => $this->purchase->id])->mountAction('addPayment')
        ->assertSchemaStateSet(['source' => 'box', 'account_id' => $safe->id], 'mountedActionSchema0')
        ->fillForm(['amount' => 100, 'paid_at' => now()->toDateTimeString()], 'mountedActionSchema0')->callMountedAction()->assertHasNoActionErrors();
    expect(Payment::query()->sole()->account_id)->toBe($safe->id)->and(($this->expected)())->toEqual(1000.0);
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
