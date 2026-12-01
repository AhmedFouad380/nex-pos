<?php

namespace App\Domain\Payroll\Models;

use App\Domain\Finance\Models\Payment;
use App\Domain\Foundation\Models\Location;
use App\Support\Audit\Audited;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The part of a payroll line another branch pays, by its own voucher from that branch. */
class PayrollLinePart extends Model
{
    use Audited;

    protected $fillable = ['payroll_line_id', 'location_id', 'amount', 'payment_id'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:4'];
    }

    /** @return BelongsTo<PayrollLine, $this> */
    public function line(): BelongsTo
    {
        return $this->belongsTo(PayrollLine::class, 'payroll_line_id');
    }

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'location_id');
    }

    /** @return BelongsTo<Payment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id');
    }
}
