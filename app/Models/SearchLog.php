<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One search somebody ran. Written by SearchLogger, read only in the admin panel. */
class SearchLog extends Model
{
    use MassPrunable;

    public const SOURCES = [
        'directory' => 'Member directory',
        'api_directory' => 'Member directory (app/API)',
        'global' => 'Site search',
        'claim_profile' => 'Claim a profile',
        'business' => 'Business directory',
        'jobs' => 'Job board',
        'loan_guarantor' => 'Loan guarantor picker',
    ];

    public $timestamps = false;

    protected $fillable = ['user_id', 'impersonator_id', 'source', 'term', 'filters', 'results_count', 'ip_address', 'searched_at'];

    protected $casts = [
        'filters' => 'array',
        'results_count' => 'integer',
        'searched_at' => 'datetime',
    ];

    public function prunable(): Builder
    {
        return static::where('searched_at', '<', now()->subDays(max(1, config('search.log_retention_days'))));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function impersonator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'impersonator_id')->withTrashed();
    }
}
