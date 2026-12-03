<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A file on a private report. Its content on disk and its name are encrypted; neither disk nor path is ever sent out. */
class PrivateReportFile extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $hidden = ['disk', 'path'];

    protected function casts(): array
    {
        return ['from_admin' => 'boolean', 'original_name' => 'encrypted'];
    }
}
