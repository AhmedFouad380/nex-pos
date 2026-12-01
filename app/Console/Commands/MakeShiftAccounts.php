<?php

namespace App\Console\Commands;

use App\Domain\CashManagement\Services\BranchCash;
use App\Domain\Foundation\Models\Location;
use Illuminate\Console\Command;

/** Each branch's shifts on its own نقدية ورديات account, apart from the boxes (see BranchCash::makeShiftAccount). */
class MakeShiftAccounts extends Command
{
    protected $signature = 'cash:shift-accounts {--location=* : only these branch ids}';

    protected $description = 'Give every branch its own shift cash account, apart from the cash boxes';

    public function handle(BranchCash $cash): int
    {
        $locations = Location::query()->when($this->option('location'), fn ($q, $ids) => $q->whereKey($ids))->orderBy('id')->get();
        foreach ($locations as $location) {
            $account = $cash->makeShiftAccount($location);
            $this->line($location->name.': '.($account ? $account->code.' '.$account->name : 'a shift is open — run again after it closes'));
        }

        return self::SUCCESS;
    }
}
