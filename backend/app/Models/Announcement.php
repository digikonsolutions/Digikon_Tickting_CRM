<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An announcement or a policy. Once published it is never edited, so a confirmation always refers to the same text. */
class Announcement extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['requires_ack' => 'boolean', 'archived_at' => 'datetime'];
    }

    public function acknowledgements(): HasMany
    {
        return $this->hasMany(AnnouncementAcknowledgement::class);
    }
}
