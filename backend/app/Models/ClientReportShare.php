<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A shared link to one client's monthly report (see the migration). */
class ClientReportShare extends Model
{
    protected $hidden = ['token', 'token_hash', 'payload'];

    protected $fillable = ['agency_id', 'client_id', 'work_item_id', 'created_by', 'month', 'token_hash', 'token', 'payload', 'expires_at'];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'token' => 'encrypted',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'last_viewed_at' => 'datetime',
        ];
    }

    public function isLive(): bool
    {
        return $this->revoked_at === null && $this->expires_at->isFuture();
    }
}
