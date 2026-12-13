<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One journey email to one member. The unique key stops the same step going twice for the same start date. */
class EmailJourneyLog extends Model
{
    public $timestamps = false;

    protected $fillable = ['user_id', 'journey', 'step', 'anchor', 'target_url', 'sent_at', 'clicked_at'];

    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
            'clicked_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
