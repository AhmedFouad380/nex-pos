<?php

use App\Domain\Finance\Actions\RecordJournalEntry;
use App\Domain\Finance\Actions\VoidPayment;
use App\Domain\Finance\Models\Payment;
use App\Domain\Foundation\Models\Location;
use App\Domain\Payroll\Actions\ApprovePayroll;
use App\Domain\Payroll\Actions\GeneratePayroll;
use App\Domain\Payroll\Actions\PayPayroll;
use App\Domain\Payroll\Actions\UpdatePayrollLines;
use App\Domain\Payroll\Enums\PayrollStatus;
use App\Domain\Payroll\Models\PayrollLine;
use App\Filament\Admin\Resources\Employees\Pages\EditEmployee;
use App\Filament\Admin\Resources\Employees\Pages\ViewEmployee;
use App\Filament\Admin\Resources\PayrollRuns\Pages\CreatePayrollRun;
use App\Filament\Admin\Resources\PayrollRuns\Pages\EditPayrollRun;
use App\Filament\Admin\Resources\PayrollRuns\Pages\ViewPayrollRun;
use App\Filament\Admin\Resources\Treasuries\TreasuryResource;
use App\Models\User;
use App\Support\DomainException;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;

use function Pest\Livewire\livewire;

beforeEach(function () {
    seedBaseData();
    $this->actingAs(User::query()->firstOrFail());
    Filament::setCurrentPanel('admin');
    $this->month = Carbon::parse('2026-10-01');
    $this->home = Location::query()->firstOrFail();
    $this->b = Location::query()->create(['name' => 'فرع الزلزال', 'code' => 'ZL']);
    $this->c = Location::query()->create(['name' => 'فرع الياسمين', 'code' => 'YS']);
    $this->homeBox = fundBox(20000, $this->home->id);
    $this->bBox = TreasuryResource::createBox(['name' => 'خزنة الزلزال', 'sub_type' => 'cash', 'location_id' => $this->b->id])->id;
    $this->cBox = TreasuryResource::createBox(['name' => 'خزنة الياسمين', 'sub_type' => 'cash', 'location_id' => $this->c->id])->id;
    fundBox(10000, $this->b->id);
    fundBox(10000, $this->c->id);

    // the accountant: 8000, of which the Zalzal branch bears 3000 and Yasmin 1500
    $this->accountant = makeEmployee('8000');
    $this->accountant->employeeProfile->salarySplits()->createMany([
        ['location_id' => $this->b->id, 'amount' => 3000], ['location_id' => $this->c->id, 'amount' => 1500],
    ]);
    $this->paidFrom = fn (int $box) => (float) Payment::query()->where('account_id', $box)->whereNull('voided_at')->sum('amount');
});

it('pays a salary split over branches by a voucher per branch, each from its own box', function () {
    $run = app(GeneratePayroll::class)->handle($this->month, $this->home->id);
    $line = $run->lines()->with('parts')->sole();
    expect($line->parts->pluck('amount', 'location_id')->map(fn ($a) => (float) $a)->all())->toBe([$this->b->id => 3000.0, $this->c->id => 1500.0])
        ->and((string) $line->homeAmount())->toBe('3500.0000');

    app(ApprovePayroll::class)->handle($run);
    expect(app(PayPayroll::class)->handle($run, cashMethodId()))->toBe(1);

    $vouchers = Payment::query()->where('contact_id', $this->accountant->id)->get();
    expect($vouchers)->toHaveCount(3)
        ->and($vouchers->pluck('location_id')->sort()->values()->all())->toBe(collect([$this->home->id, $this->b->id, $this->c->id])->sort()->values()->all())
        ->and(($this->paidFrom)($this->homeBox))->toEqual(3500.0)
        ->and(($this->paidFrom)($this->bBox))->toEqual(3000.0)
        ->and(($this->paidFrom)($this->cBox))->toEqual(1500.0)
        ->and($run->refresh()->status)->toBe(PayrollStatus::Paid)
        ->and((float) $run->total_paid)->toEqual(8000.0)
        ->and((float) $this->accountant->refresh()->balance)->toEqual(0.0);

    // voiding one branch's voucher leaves only that part to pay again
    $zalzal = Payment::query()->where('account_id', $this->bBox)->sole();
    app(VoidPayment::class)->handle($zalzal, 'غلط');
    expect($run->refresh()->status)->toBe(PayrollStatus::PartiallyPaid)->and((float) $run->total_paid)->toEqual(5000.0);
    app(PayPayroll::class)->handle($run, cashMethodId());
    expect(Payment::query()->where('contact_id', $this->accountant->id)->whereNull('voided_at')->count())->toBe(3)
        ->and($run->refresh()->status)->toBe(PayrollStatus::Paid);
    assertLedgerConsistent();
});

it('takes additions and deductions on the own branch, and refuses a month whose net is below the other branches\' parts', function () {
    $run = app(GeneratePayroll::class)->handle($this->month, $this->home->id);
    $line = $run->lines()->sole();
    $values = fn (array $over) => [$line->id => [...$line->only(PayrollLine::EDITABLE), ...$over]];

    app(UpdatePayrollLines::class)->handle($run, $values(['bonus' => 500, 'penalties' => 200]));
    expect((string) $line->refresh()->load('parts')->homeAmount())->toBe('3800.0000'); // 8000 + 500 − 200 − 4500

    expect(fn () => app(UpdatePayrollLines::class)->handle($run, $values(['penalties' => 4600])))
        ->toThrow(DomainException::class, 'أقل من المبالغ الموزعة');

    // this month only: Yasmin bears nothing, Zalzal 2000
    app(UpdatePayrollLines::class)->handle($run, [$line->id => [...$line->only(PayrollLine::EDITABLE),
        'parts' => [['location_id' => $this->b->id, 'amount' => 2000], ['location_id' => $this->c->id, 'amount' => 0]]]]);
    expect($line->refresh()->parts()->pluck('amount', 'location_id')->map(fn ($a) => (float) $a)->all())->toBe([$this->b->id => 2000.0])
        ->and($this->accountant->employeeProfile->salarySplits()->count())->toBe(2); // the standing split is untouched

    expect(fn () => app(UpdatePayrollLines::class)->handle($run, [$line->id => [...$line->only(PayrollLine::EDITABLE),
        'parts' => [['location_id' => $this->home->id, 'amount' => 100]]]]))->toThrow(DomainException::class);
});

it('pays from a chosen box, and stops when a box does not hold the salaries', function () {
    $safe = TreasuryResource::createBox(['name' => 'الخزينة الرئيسية', 'sub_type' => 'cash']);
    $run = app(GeneratePayroll::class)->handle($this->month, $this->home->id);
    app(ApprovePayroll::class)->handle($run);

    // the safe is empty: nothing is paid, and the form says which box falls short
    $preview = app(PayPayroll::class)->preview($run, cashMethodId(), null, $safe->id);
    expect(collect($preview)->firstWhere('box.id', $safe->id)['needed'])->toEqual('3500')
        ->and(fn () => app(PayPayroll::class)->handle($run, cashMethodId(), accountId: $safe->id))->toThrow(DomainException::class, 'الخزينة الرئيسية')
        ->and(Payment::query()->count())->toBe(0);

    fundBox(5000); // into the home branch box
    app(RecordJournalEntry::class)->handle(now()->subMonth(), 'تمويل', [
        ['account_id' => $safe->id, 'debit' => 4000], ['account_id' => $this->homeBox, 'credit' => 4000],
    ]);
    app(PayPayroll::class)->handle($run, cashMethodId(), accountId: $safe->id);
    expect(($this->paidFrom)($safe->id))->toEqual(3500.0) // the own-branch part from the chosen box
        ->and(($this->paidFrom)($this->bBox))->toEqual(3000.0) // the other branches' parts from their own boxes
        ->and(($this->paidFrom)($this->cBox))->toEqual(1500.0);
});

it('pays from the screen: the branch box comes up by itself and can be changed', function () {
    $run = app(GeneratePayroll::class)->handle($this->month, $this->home->id);
    app(ApprovePayroll::class)->handle($run);
    $safe = TreasuryResource::createBox(['name' => 'الخزينة الرئيسية', 'sub_type' => 'cash']);

    $page = livewire(ViewPayrollRun::class, ['record' => $run->id])->mountAction('pay')
        ->assertSchemaStateSet(['location_id' => $this->home->id, 'account_id' => $this->homeBox], 'mountedActionSchema0');
    // another box that can't cover the salaries: the payout stops with the reason, nothing is paid
    $page->fillForm(['account_id' => $safe->id], 'mountedActionSchema0')->callMountedAction();
    expect(Payment::query()->count())->toBe(0);
    $page = livewire(ViewPayrollRun::class, ['record' => $run->id])->mountAction('pay');

    $page->fillForm(['account_id' => $this->homeBox], 'mountedActionSchema0')->callMountedAction()->assertHasNoActionErrors();
    expect(($this->paidFrom)($this->homeBox))->toEqual(3500.0)->and($run->refresh()->status)->toBe(PayrollStatus::Paid);
});

it('sets the split on the employee: other branches only, never more than the salary', function () {
    livewire(EditEmployee::class, ['record' => $this->accountant->id])->assertOk()
        ->fillForm(['employeeProfile.salarySplits' => [
            ['location_id' => $this->b->id, 'amount' => 6000], ['location_id' => $this->c->id, 'amount' => 3000],
        ]])->call('save')->assertHasFormErrors();

    livewire(EditEmployee::class, ['record' => $this->accountant->id])
        ->fillForm(['employeeProfile.salarySplits' => [['location_id' => $this->b->id, 'amount' => 2500]]])
        ->call('save')->assertHasNoFormErrors();
    expect($this->accountant->employeeProfile->salarySplits()->pluck('amount', 'location_id')->map(fn ($a) => (float) $a)->all())
        ->toBe([$this->b->id => 2500.0]);

    livewire(ViewEmployee::class, ['record' => $this->accountant->id])->assertOk()->assertSee('فرع الزلزال: 2,500.00');
});

it('carries the split onto the payroll made from the screen, editable for the month', function () {
    $create = livewire(CreatePayrollRun::class)
        ->fillForm(['period' => $this->month->toDateString(), 'location_id' => $this->home->id]);
    $key = array_key_first($create->get('data.lines'));
    expect($create->get("data.lines.{$key}.parts"))->toEqual([
        ['location_id' => $this->b->id, 'amount' => 3000.0], ['location_id' => $this->c->id, 'amount' => 1500.0],
    ]);

    $create->set("data.lines.{$key}.parts", [['location_id' => $this->b->id, 'amount' => 1000]])->call('create')->assertHasNoFormErrors();
    $line = PayrollLine::query()->sole();
    expect($line->parts()->pluck('amount', 'location_id')->map(fn ($a) => (float) $a)->all())->toBe([$this->b->id => 1000.0]);

    $edit = livewire(EditPayrollRun::class, ['record' => $line->payroll_run_id])->assertOk();
    expect(collect($edit->get('data.lines'))->first()['parts'])->toEqual([['location_id' => $this->b->id, 'amount' => 1000]]);
    livewire(ViewPayrollRun::class, ['record' => $line->payroll_run_id])->assertOk()->assertSee('فرع الزلزال: 1,000.00');
});
