<?php

use App\Domain\Finance\Actions\RecordJournalEntry;
use App\Domain\Finance\Models\Payment;
use App\Domain\Foundation\Models\Location;
use App\Domain\Payroll\Actions\ApprovePayroll;
use App\Domain\Payroll\Actions\GeneratePayroll;
use App\Domain\Payroll\Actions\PayPayroll;
use App\Domain\Payroll\Enums\PayrollStatus;
use App\Domain\Payroll\Models\PayrollLine;
use App\Filament\Admin\Resources\Employees\Pages\EditEmployee;
use App\Filament\Admin\Resources\Employees\Pages\ViewEmployee;
use App\Filament\Admin\Resources\PayrollRuns\Pages\CreatePayrollRun;
use App\Filament\Admin\Resources\PayrollRuns\Pages\ViewPayrollRun;
use App\Filament\Admin\Resources\Treasuries\TreasuryResource;
use App\Models\User;
use App\Support\DomainException;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;

use function Pest\Livewire\livewire;

/** A salary split over branches: the employee shows in each branch's payroll with that branch's amount. */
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

    // the accountant: 8000 + 400 allowances, of which the Zalzal branch bears 3000 and Yasmin 1500
    $this->accountant = makeEmployee('8000', ['fixed_allowances' => 400]);
    $this->accountant->employeeProfile->salarySplits()->createMany([
        ['location_id' => $this->b->id, 'amount' => 3000], ['location_id' => $this->c->id, 'amount' => 1500],
    ]);
    $this->paidFrom = fn (int $box) => (float) Payment::query()->where('account_id', $box)->whereNull('voided_at')->sum('amount');
    $this->lineIn = fn ($run) => $run->lines()->where('contact_id', $this->accountant->id)->sole();
});

it('puts the employee on each branch payroll with its amount, the rest and the allowances on the own branch', function () {
    $zalzal = app(GeneratePayroll::class)->handle($this->month, $this->b->id);
    $own = app(GeneratePayroll::class)->handle($this->month, $this->home->id);

    expect(($this->lineIn)($zalzal))->location_id->toBe($this->b->id)->base_salary->toBe('3000.0000')->allowances->toBe('0.0000')->net->toBe('3000.0000')
        ->and(($this->lineIn)($own))->location_id->toBe($this->home->id)->base_salary->toBe('3500.0000')->allowances->toBe('400.0000')->net->toBe('3900.0000');

    // each branch pays its line from its own box
    foreach ([$zalzal, $own] as $run) {
        app(ApprovePayroll::class)->handle($run);
        app(PayPayroll::class)->handle($run, cashMethodId());
        expect($run->refresh()->status)->toBe(PayrollStatus::Paid);
    }
    expect(($this->paidFrom)($this->bBox))->toEqual(3000.0)
        ->and(($this->paidFrom)($this->homeBox))->toEqual(3900.0)
        ->and(Payment::query()->where('account_id', $this->bBox)->sole()->location_id)->toBe($this->b->id);

    // Yasmin's share is still to come, once
    $yasmin = app(GeneratePayroll::class)->handle($this->month, $this->c->id);
    expect(($this->lineIn)($yasmin)->net)->toBe('1500.0000')
        ->and(fn () => app(GeneratePayroll::class)->handle($this->month, $this->c->id))->toThrow(DomainException::class);
    assertLedgerConsistent();
});

it('lists every share once on an all-branches payroll', function () {
    $run = app(GeneratePayroll::class)->handle($this->month, null);
    expect($run->lines()->where('contact_id', $this->accountant->id)->orderBy('location_id')->pluck('net', 'location_id')->all())
        ->toBe([$this->home->id => '3900.0000', $this->b->id => '3000.0000', $this->c->id => '1500.0000']);

    app(ApprovePayroll::class)->handle($run);
    app(PayPayroll::class)->handle($run, cashMethodId());
    expect(($this->paidFrom)($this->homeBox))->toEqual(3900.0)
        ->and(($this->paidFrom)($this->bBox))->toEqual(3000.0)
        ->and(($this->paidFrom)($this->cBox))->toEqual(1500.0)
        ->and((float) $this->accountant->refresh()->balance)->toEqual(0.0);
});

it('shows the share on the branch payroll page, and edits it there for the month', function () {
    $create = livewire(CreatePayrollRun::class)->fillForm(['period' => $this->month->toDateString(), 'location_id' => $this->b->id]);
    $key = collect($create->get('data.lines'))->search(fn ($row) => $row['contact_id'] === $this->accountant->id);
    expect($create->get("data.lines.{$key}.employee"))->toContain('نصيب فرع فرع الزلزال')
        ->and((float) $create->get("data.lines.{$key}.base_salary"))->toBe(3000.0);

    $create->set("data.lines.{$key}.base_salary", 2000)->call('create')->assertHasNoFormErrors();
    $line = PayrollLine::query()->where('contact_id', $this->accountant->id)->sole();
    expect($line->location_id)->toBe($this->b->id)->and($line->net)->toBe('2000.0000')
        ->and($this->accountant->employeeProfile->salarySplits()->where('location_id', $this->b->id)->value('amount'))->toBe('3000.0000');

    livewire(ViewPayrollRun::class, ['record' => $line->payroll_run_id])->assertOk()->assertSee('نصيب فرع فرع الزلزال');
});

it('pays from a chosen box, and stops when a box does not hold the salaries', function () {
    $safe = TreasuryResource::createBox(['name' => 'الخزينة الرئيسية', 'sub_type' => 'cash']);
    $run = app(GeneratePayroll::class)->handle($this->month, $this->home->id);
    app(ApprovePayroll::class)->handle($run);

    $preview = app(PayPayroll::class)->preview($run, cashMethodId(), null, $safe->id);
    expect((string) collect($preview)->firstWhere('box.id', $safe->id)['needed'])->toBe('3900.0000')
        ->and(fn () => app(PayPayroll::class)->handle($run, cashMethodId(), accountId: $safe->id))->toThrow(DomainException::class, 'الخزينة الرئيسية')
        ->and(Payment::query()->count())->toBe(0);

    app(RecordJournalEntry::class)->handle(now()->subMonth(), 'تمويل', [
        ['account_id' => $safe->id, 'debit' => 4000], ['account_id' => $this->homeBox, 'credit' => 4000],
    ]);
    app(PayPayroll::class)->handle($run, cashMethodId(), accountId: $safe->id);
    expect(($this->paidFrom)($safe->id))->toEqual(3900.0);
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

    livewire(ViewPayrollRun::class, ['record' => $run->id])->mountAction('pay')
        ->fillForm(['account_id' => $this->homeBox], 'mountedActionSchema0')->callMountedAction()->assertHasNoActionErrors();
    expect(($this->paidFrom)($this->homeBox))->toEqual(3900.0)->and($run->refresh()->status)->toBe(PayrollStatus::Paid);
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
