<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One month's results of one ad account. The agency sees it once it is published. */
class AdReport extends Model
{
    public const FIGURES = ['impressions', 'clicks', 'leads', 'conversions'];

    protected $fillable = ['ad_account_id', 'month', 'spend', 'impressions', 'clicks', 'leads', 'conversions', 'summary', 'next_steps', 'published_at', 'author_id'];

    protected function casts(): array
    {
        return ['spend' => 'float', 'impressions' => 'integer', 'clicks' => 'integer', 'leads' => 'integer', 'conversions' => 'integer', 'published_at' => 'datetime'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(AdAccount::class, 'ad_account_id');
    }
}
