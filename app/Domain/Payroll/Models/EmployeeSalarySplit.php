<?php

namespace App\Domain\Payroll\Models;

use App\Domain\Foundation\Models\Location;
use App\Support\Audit\Audited;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A fixed part of an employee's monthly salary borne by another branch (the rest stays on their own branch). */
class EmployeeSalarySplit extends Model
{
    use Audited;

    protected $fillable = ['employee_profile_id', 'location_id', 'amount'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:4'];
    }

    /** @return BelongsTo<EmployeeProfile, $this> */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(EmployeeProfile::class, 'employee_profile_id');
    }

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'location_id');
    }
}
