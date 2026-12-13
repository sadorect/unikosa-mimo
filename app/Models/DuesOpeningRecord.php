<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One name from the association's 2022/23 dues list. */
class DuesOpeningRecord extends Model
{
    protected $fillable = ['set_year', 'sn', 'name', 'amount_due', 'note', 'user_id', 'suggested_user_id', 'linked_by', 'linked_at'];

    protected $casts = ['set_year' => 'integer', 'sn' => 'integer', 'amount_due' => 'integer', 'linked_at' => 'datetime'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function suggestedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'suggested_user_id');
    }

    public function linker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'linked_by');
    }

    /** "PAID", "PAID (₦2,000 credit)" or "₦6,600", as the list put it. */
    public function statusLabel(): string
    {
        if ($this->amount_due === 0) {
            return 'Paid';
        }

        return $this->amount_due < 0
            ? 'Paid, ' . DuesLedgerEntry::naira(-$this->amount_due) . ' in credit'
            : DuesLedgerEntry::naira($this->amount_due) . ' owed';
    }
}
