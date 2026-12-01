<?php

namespace App\Domain\Finance\Models;

use App\Domain\Finance\Enums\AccountSubType;
use App\Domain\Finance\Enums\AccountType;
use App\Domain\Foundation\Models\Currency;
use App\Models\User;
use App\Support\Audit\Audited;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Account extends Model
{
    use Audited;

    /** Mirrors DB defaults so freshly created models are complete (strict mode). */
    protected $attributes = [
        'is_system' => false,
        'is_postable' => true,
        'in_pos' => false,
        'is_active' => true,
    ];

    protected $fillable = [
        'parent_id',
        'code',
        'name',
        'type',
        'sub_type',
        'is_system',
        'is_postable',
        'is_active',
        'in_pos',
        'bank_name',
        'account_number',
        'currency_id',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'type' => AccountType::class,
            'sub_type' => AccountSubType::class,
            'is_system' => 'boolean',
            'is_postable' => 'boolean',
            'is_active' => 'boolean',
            'in_pos' => 'boolean',
        ];
    }

    /** @return BelongsTo<Account, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'parent_id');
    }

    /** @return BelongsTo<Currency, $this> */
    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency_id');
    }

    /** @return HasMany<Account, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(Account::class, 'parent_id');
    }

    /** @return HasMany<JournalLine, $this> */
    public function journalLines(): HasMany
    {
        return $this->hasMany(JournalLine::class, 'account_id');
    }

    /** Who may work on this cash box / bank; nobody linked = open to everyone. @return BelongsToMany<User, $this> */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'account_user');
    }

    /**
     * Boxes the user may pick: those open to everyone and those linked to them (the super admin: all).
     *
     * @param  Builder<Account>  $query
     */
    public function scopeUsableBy(Builder $query, ?User $user): void
    {
        if ($user?->isSuperAdmin()) {
            return;
        }
        $query->where(fn (Builder $query) => $query->whereDoesntHave('users')
            ->orWhereHas('users', fn (Builder $query) => $query->whereKey($user?->getKey() ?? 0)));
    }

    public function isUsableBy(?User $user): bool
    {
        return static::query()->whereKey($this->getKey())->usableBy($user)->exists();
    }
}
