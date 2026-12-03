<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PrivateReportMessage extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['private_report_id', 'from_admin', 'body'];

    protected function casts(): array
    {
        return ['body' => 'encrypted', 'from_admin' => 'boolean', 'created_at' => 'datetime'];
    }
}
