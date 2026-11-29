<?php

namespace App\Models;

use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;

class AuditLogArchive extends Model
{
    public $table = 'audit_logs_archive';

    protected $fillable = [
        'original_id',
        'description',
        'subject_id',
        'subject_type',
        'user_id',
        'properties',
        'host',
        'archived_at',
    ];

    protected $casts = [
        'properties' => 'collection',
        'archived_at' => 'datetime',
    ];

    protected function serializeDate(DateTimeInterface $date)
    {
        return $date->format('Y-m-d H:i:s');
    }

    public function getCreatedAtAttribute($value)
    {
        return $value ? Carbon::parse($value)->format(config('panel.view_date_format') . ' ' . config('panel.time_format')) : null;
    }
}
