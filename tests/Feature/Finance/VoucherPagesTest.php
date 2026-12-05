<?php

use App\Domain\Finance\Actions\RecordPayment;
use App\Domain\Finance\Enums\AccountSubType;
use App\Domain\Finance\Enums\PaymentDirection;
use App\Domain\Finance\Models\Account;
use App\Domain\Finance\Models\Payment;
use App\Domain\Finance\Models\PaymentMethod;
use App\Domain\Foundation\Models\Location;
use App\Filament\Admin\Resources\PaymentVouchers\Pages\ListPaymentVouchers;
use App\Filament\Admin\Resources\PaymentVouchers\Pages\ViewPaymentVoucher;
use App\Filament\Admin\Resources\PaymentVouchers\PaymentVoucherResource;
use App\Filament\Admin\Resources\ReceiptVouchers\Pages\ListReceiptVouchers;
use App\Filament\Admin\Resources\ReceiptVouchers\Pages\ViewReceiptVoucher;
use App\Filament\Admin\Resources\ReceiptVouchers\ReceiptVoucherResource;
use App\Filament\Admin\Support\PaymentActions;
use App\Filament\Admin\Support\VoucherResource;
use App\Models\User;
use Filament\Facades\Filament;
use Spatie\Permission\Models\Role;

use function Pest\Livewire\livewire;

beforeEach(function () {
    seedBaseData();
    $this->actingAs(User::query()->firstOrFail());
    Filament::setCurrentPanel('admin');
    $this->location = Location::query()->firstOrFail();
    $this->voucher = fn (array $data) => [
        'location_id' => $this->location->id, 'payment_method_id' => cashMethodId(), 'paid_at' => now()->toDateTimeString(), ...$data,
    ];
});

it('receives from a customer on the receipt vouchers page and settles the open invoice', function () {
    $tea = makeVariation([], ['sell_price' => 10, 'sell_price_inc_tax' => 10]);
    makePurchase(makeSupplier(), [[$tea, 10, 6]]);
    $customer = makeCustomer();
    $sale = sell([[$tea, 3]], [], ['customerId' => $customer->id, 'cashSessionId' => openSession()->id]);

    livewire(ListReceiptVouchers::class)->assertOk()
        ->callAction('newVoucher', ($this->voucher)(['party' => 'customer', 'contact_id' => $customer->id, 'amount' => 30, 'auto_allocate' => true]))
        ->assertHasNoActionErrors();

    $receipt = Payment::query()->where('direction', PaymentDirection::In)->where('contact_id', $customer->id)->sole();
    expect((float) $sale->refresh()->due_total)->toBe(0.0)
        ->and(VoucherResource::urlFor($receipt))->toContain('receipt-vouchers');

    livewire(ViewReceiptVoucher::class, ['record' => $receipt->id])->assertOk()->assertSee($receipt->number);
});

it('takes a customer found by searching, past the first names listed', function () {
    foreach (range(1, 55) as $i) {
        makeCustomer(['name' => 'أ عميل '.$i]);
    }
    $late = makeCustomer(['name' => 'ي آخر عميل']);

    livewire(ListReceiptVouchers::class)
        ->callAction('newVoucher', ($this->voucher)(['party' => 'customer', 'contact_id' => $late->id, 'amount' => 20]))
        ->assertHasNoActionErrors();
    expect(Payment::query()->where('contact_id', $late->id)->exists())->toBeTrue();

    // a supplier is still not a customer
    livewire(ListReceiptVouchers::class)
        ->callAction('newVoucher', ($this->voucher)(['party' => 'customer', 'contact_id' => makeSupplier()->id, 'amount' => 20]))
        ->assertHasActionErrors(['contact_id']);
});

it('pays a supplier on the payment vouchers page and keeps each page to its own direction', function () {
    $supplier = makeSupplier();

    livewire(ListPaymentVouchers::class)
        ->callAction('newVoucher', ($this->voucher)(['party' => 'supplier', 'contact_id' => $supplier->id, 'amount' => 75]))
        ->assertHasNoActionErrors();

    $paid = Payment::query()->where('contact_id', $supplier->id)->sole();
    expect($paid->direction)->toBe(PaymentDirection::Out);

    livewire(ListPaymentVouchers::class)->assertCanSeeTableRecords([$paid]);
    livewire(ListReceiptVouchers::class)->assertCanNotSeeTableRecords([$paid]);
    livewire(ViewPaymentVoucher::class, ['record' => $paid->id])->assertOk();
    $this->get(VoucherResource::urlFor($paid))->assertOk();
});

it('does not take a supplier on the customer option', function () {
    $supplier = makeSupplier();

    livewire(ListReceiptVouchers::class)
        ->callAction('newVoucher', ($this->voucher)(['party' => 'customer', 'contact_id' => $supplier->id, 'amount' => 10]));

    expect(Payment::query()->count())->toBe(0);

    // a bill paid from the drawer: the other side of the entry is the chosen account
    $rent = Account::query()->where('is_postable', true)->where('type', 'expense')->value('id');
    livewire(ListPaymentVouchers::class)
        ->callAction('newVoucher', ($this->voucher)(['party' => 'account', 'counter_account_id' => $rent, 'amount' => 300]))
        ->assertHasNoActionErrors();
    expect(Payment::query()->sole())->contact_id->toBeNull()->counter_account_id->toBe($rent);
});

it('pays an employee from the box and takes money back from them into it', function () {
    $employee = makeEmployee('5000');

    livewire(ListPaymentVouchers::class)
        ->callAction('newVoucher', ($this->voucher)(['party' => 'employee', 'contact_id' => $employee->id, 'amount' => 100]))
        ->assertHasNoActionErrors();
    livewire(ListReceiptVouchers::class)
        ->callAction('newVoucher', ($this->voucher)(['party' => 'employee', 'contact_id' => $employee->id, 'amount' => 40]))
        ->assertHasNoActionErrors();

    expect(Payment::query()->where('contact_id', $employee->id)->where('direction', PaymentDirection::Out)->sole()->amount)->toEqual('100.0000')
        ->and(Payment::query()->where('contact_id', $employee->id)->where('direction', PaymentDirection::In)->sole()->amount)->toEqual('40.0000')
        ->and((float) $employee->fresh()->balance)->toEqual(60.0);

    // the employee option takes employees only
    livewire(ListReceiptVouchers::class)
        ->callAction('newVoucher', ($this->voucher)(['party' => 'employee', 'contact_id' => makeSupplier()->id, 'amount' => 10]));
    expect(Payment::query()->count())->toBe(2);
});

it('takes money on an account and pays a bill from an account', function () {
    // the owner puts cash in the box: the other side of the entry is his capital
    $capital = Account::query()->where('sub_type', AccountSubType::Capital)->value('id');
    livewire(ListReceiptVouchers::class)
        ->callAction('newVoucher', ($this->voucher)(['party' => 'account', 'amount' => 10]))
        ->assertHasActionErrors(['counter_account_id']);
    livewire(ListReceiptVouchers::class)
        ->callAction('newVoucher', ($this->voucher)(['party' => 'account', 'counter_account_id' => $capital, 'amount' => 5000]))
        ->assertHasNoActionErrors();
    $deposit = Payment::query()->sole();
    expect($deposit->direction)->toBe(PaymentDirection::In)->and($deposit->contact_id)->toBeNull()
        ->and($deposit->counter_account_id)->toBe($capital)
        ->and(accountBalance(AccountSubType::Capital))->toEqual(-5000.0);
    $this->get(route('vouchers.print', $deposit))->assertOk()->assertSee($deposit->counterAccount->name);

    // a bill paid from the drawer: the other side of the entry is the chosen account
    $rent = Account::query()->where('is_postable', true)->where('type', 'expense')->value('id');
    livewire(ListPaymentVouchers::class)
        ->callAction('newVoucher', ($this->voucher)(['party' => 'account', 'counter_account_id' => $rent, 'amount' => 300]))
        ->assertHasNoActionErrors();
    expect(Payment::query()->where('direction', PaymentDirection::Out)->sole())->contact_id->toBeNull()->counter_account_id->toBe($rent);
});

it('lists vouchers only; money taken on an invoice stays on the invoice and its page still opens', function () {
    $tea = makeVariation([], ['sell_price' => 10, 'sell_price_inc_tax' => 10]);
    makePurchase(makeSupplier(), [[$tea, 10, 6]]);
    $customer = makeCustomer();
    sell([[$tea, 2]], [cash(20)], ['customerId' => $customer->id, 'cashSessionId' => openSession()->id]);
    $tendered = Payment::query()->where('direction', PaymentDirection::In)->sole();
    livewire(ListReceiptVouchers::class)
        ->callAction('newVoucher', ($this->voucher)(['party' => 'customer', 'contact_id' => $customer->id, 'amount' => 5]));
    $voucher = Payment::query()->where('direction', PaymentDirection::In)->whereKeyNot($tendered->id)->sole();

    livewire(ListReceiptVouchers::class)->assertCanSeeTableRecords([$voucher])->assertCanNotSeeTableRecords([$tendered]);
    livewire(ViewReceiptVoucher::class, ['record' => $tendered->id])->assertOk();
});

it('opens each voucher page with its own permission, not with view payments', function () {
    $role = Role::create(['name' => 'صرف فقط', 'guard_name' => 'web']);
    $role->givePermissionTo(['admin.access', 'payments.view', 'vouchers.payment']);
    $user = User::factory()->create();
    $user->assignRole($role);
    $this->actingAs($user);

    expect(PaymentVoucherResource::canViewAny())->toBeTrue()
        ->and(ReceiptVoucherResource::canViewAny())->toBeFalse();

    $role->givePermissionTo('vouchers.receipt');
    $user->unsetRelation('roles')->forgetCachedPermissions();
    expect(ReceiptVoucherResource::canViewAny())->toBeTrue();
});

it('pays a voucher from another box chosen by the accountant, outside the shift; a cashier stays on the branch box', function () {
    $session = openSession(); // nothing in the drawer
    $custody = Account::query()->create(['code' => '1029901', 'name' => 'عهدة المحاسب', 'type' => 'asset', 'sub_type' => 'cash', 'is_postable' => true]);
    fillBox($custody->id, 250);
    $supplier = makeSupplier();

    livewire(ListPaymentVouchers::class)
        ->mountAction('newVoucher')->setActionData(['party' => 'supplier', 'location_id' => $this->location->id])
        ->assertActionDataSet(['account_id' => app(RecordPayment::class)
            ->accountFor(PaymentMethod::query()->findOrFail(cashMethodId()), $this->location->id)])
        // with the shift open, the money comes from it unless "a box" is picked
        ->assertActionDataSet(['source' => 'shift'])
        ->setActionData(['contact_id' => $supplier->id, 'amount' => 250, 'source' => 'box', 'account_id' => $custody->id, 'paid_at' => now()->toDateTimeString()])
        ->callMountedAction()->assertHasNoActionErrors();

    $payment = Payment::query()->where('contact_id', $supplier->id)->sole();
    expect($payment->account_id)->toBe($custody->id)->and($payment->cash_session_id)->toBeNull();

    // a cashier cannot pick the box: the branch drawer, which holds nothing
    $cashier = User::factory()->create();
    $cashier->assignRole('cashier');
    $cashier->locations()->attach($this->location->id);
    $this->actingAs($cashier);
    expect(PaymentActions::chosenBox(['account_id' => $custody->id]))->toBeNull();
});
