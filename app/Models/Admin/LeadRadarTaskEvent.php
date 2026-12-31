<?php

namespace App\Models\Admin;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;

class LeadRadarTaskEvent extends Model
{
    /** @var string */
    protected $table = 'lead_radar_task_events';

    /** @var array<int, string> */
    protected $fillable = [
        'task_id',
        'seq',
        'event_type',
        'stage',
        'summary',
        'payload_json',
        'event_created_at',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'seq' => 'integer',
        'payload_json' => 'array',
        'event_created_at' => 'datetime',
    ];

    /**
     * 统一按应用时区格式化序列化日期字符串。
     *
     * @param DateTimeInterface $date
     * @return string
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    protected function serializeDate(DateTimeInterface $date): string
    {
        return $date->format('Y-m-d H:i:s');
    }
}
