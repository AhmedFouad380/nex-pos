<?php

use App\Domain\CashManagement\Actions\CloseCashSession;
use App\Domain\CashManagement\Services\BranchCash;
use App\Domain\Finance\Enums\AccountSubType;
use App\Domain\Finance\Models\Account;
use App\Domain\Foundation\Models\Location;
use App\Filament\Admin\Resources\CashHandovers\Pages\ReceiveBranchCash as ReceiveBranchCashPage;
use App\Filament\Admin\Resources\Treasuries\Pages\ManageTreasuries;
use App\Filament\Admin\Resources\Treasuries\TreasuryResource;
use App\Filament\Support\AccountOptions;
use App\Models\User;
use Filament\Facades\Filament;

use function Pest\Livewire\livewire;

/** نقدية الورديات: each branch's shifts on an account of their own, never one of the boxes. */
beforeEach(function () {
    seedBaseData();
    $this->actingAs(User::query()->firstOrFail());
    Filament::setCurrentPanel('admin');
    $this->cash = app(BranchCash::class);
    $this->location = Location::query()->firstOrFail();
    $this->other = Location::query()->create(['name' => 'فرع الزلزال', 'code' => 'ZL']);
    $this->ids = fn (array $options) => collect($options)->flatMap(fn (array $group) => array_keys($group))->all();
});

it('gives each branch its own shift cash account, out of every box list', function () {
    $this->artisan('cash:shift-accounts')->assertSuccessful();

    $first = Account::query()->findOrFail($this->cash->boxFor($this->location->id));
    $second = Account::query()->findOrFail($this->cash->boxFor($this->other->id));
    expect($first->sub_type)->toBe(AccountSubType::ShiftCash)->and($second->sub_type)->toBe(AccountSubType::ShiftCash)
        ->and($first->id)->not->toBe($second->id)
        ->and($second->name)->toContain('فرع الزلزال')
        ->and(($this->ids)(AccountOptions::money()))->not->toContain($first->id, $second->id);
    livewire(ManageTreasuries::class)->assertCanNotSeeTableRecords([$first, $second]);

    // run again: nothing changes
    $this->artisan('cash:shift-accounts')->assertSuccessful();
    expect($this->cash->boxFor($this->location->id))->toBe($first->id);
});

it('receives a shift from its shift cash into any box, the branch box first', function () {
    $this->artisan('cash:shift-accounts')->assertSuccessful();
    $safe = TreasuryResource::createBox(['name' => 'خزنة الفرع', 'sub_type' => 'cash', 'safe_location_id' => $this->location->id]);
    $other = TreasuryResource::createBox(['name' => 'خزنة المحاسب', 'sub_type' => 'cash']);
    $shift = openSession();
    $tea = makeVariation([], ['sell_price' => 10, 'sell_price_inc_tax' => 10]);
    makePurchase(makeSupplier(), [[$tea, 20, 6]]);
    sell([[$tea, 10]], [cash(100)], ['cashSessionId' => $shift->id]);
    app(CloseCashSession::class)->handle($shift, 100);

    $page = livewire(ReceiveBranchCashPage::class, ['location' => $this->location->id])->mountAction('receive');
    expect((int) $page->get('mountedActions.0.data.to_account_id'))->toBe($safe->id);
    $page->fillForm(['amount' => 100, 'kept_float' => 0, 'to_account_id' => $other->id])->callMountedAction()->assertHasNoActionErrors();
    $shiftCash = $this->cash->boxFor($this->location->id);
    expect((float) (string) $this->cash->balances([$shiftCash])[$shiftCash])->toEqual(0.0)
        ->and((float) (string) $this->cash->balances([$other->id])[$other->id])->toEqual(100.0);
});
