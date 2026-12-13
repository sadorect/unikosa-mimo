<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a member's dues statement. Amounts are kobo: positive is owed,
 * negative is paid or credited. Entries are never edited by hand; a mistake
 * is corrected with an adjustment, so the statement keeps its history.
 */
class DuesLedgerEntry extends Model
{
    /** Kinds the ledger generates and keeps in step with the rules itself. */
    public const GENERATED = ['registration', 'annual', 'opening'];

    public const METHODS = ['bank_transfer' => 'Bank transfer', 'cash' => 'Cash', 'online' => 'Online', 'other' => 'Other'];

    protected $fillable = [
        'user_id', 'kind', 'year', 'charge_key', 'amount', 'description', 'paid_on',
        'method', 'reference', 'dues_opening_record_id', 'recorded_by',
    ];

    protected $casts = ['amount' => 'integer', 'year' => 'integer', 'paid_on' => 'date'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public static function naira(int $kobo): string
    {
        $naira = $kobo / 100;

        return '₦' . number_format($naira, fmod($naira, 1.0) == 0.0 ? 0 : 2);
    }
}
