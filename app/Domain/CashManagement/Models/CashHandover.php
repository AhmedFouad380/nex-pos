<?php

namespace App\Domain\CashManagement\Models;

use App\Domain\Finance\Models\Account;
use App\Domain\Finance\Models\AccountTransfer;
use App\Domain\Foundation\Models\Location;
use App\Models\User;
use App\Support\Audit\Audited;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** استلام نقدية الفرع: cash taken out of a branch drawer, covering the closed shifts since the last receipt. */
class CashHandover extends Model
{
    use Audited;

    protected $attributes = ['kept_float' => 0];

    protected $fillable = [
        'location_id', 'received_by', 'received_at', 'drawer_cash', 'amount', 'kept_float',
        'to_account_id', 'account_transfer_id', 'cash_session_id', 'note', 'voided_at',
    ];

    protected function casts(): array
    {
        return [
            'received_at' => 'datetime',
            'voided_at' => 'datetime',
            'drawer_cash' => 'decimal:4',
            'amount' => 'decimal:4',
            'kept_float' => 'decimal:4',
        ];
    }

    /** What should have been in the drawer but was neither taken nor left (positive = missing). */
    public function shortfall(): string
    {
        return Decimal::toDb(Decimal::of($this->drawer_cash)->minus(Decimal::of($this->amount))->minus(Decimal::of($this->kept_float)));
    }

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /** @return BelongsTo<User, $this> */
    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /** @return BelongsTo<Account, $this> */
    public function toAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'to_account_id');
    }

    /** @return BelongsTo<AccountTransfer, $this> */
    public function transfer(): BelongsTo
    {
        return $this->belongsTo(AccountTransfer::class, 'account_transfer_id');
    }

    /** The shift still open it was taken from, if any. @return BelongsTo<CashSession, $this> */
    public function fromSession(): BelongsTo
    {
        return $this->belongsTo(CashSession::class, 'cash_session_id');
    }

    /** The closed shifts it received. @return HasMany<CashSession, $this> */
    public function sessions(): HasMany
    {
        return $this->hasMany(CashSession::class, 'cash_handover_id');
    }
}
