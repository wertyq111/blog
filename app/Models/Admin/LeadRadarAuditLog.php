<?php

namespace App\Models\Admin;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;

class LeadRadarAuditLog extends Model
{
    /** @var string */
    protected $table = 'lead_radar_audit_logs';

    /** @var bool */
    public $timestamps = false;

    /** @var array<int, string> */
    protected $fillable = [
        'actor_id',
        'actor_name',
        'action',
        'target_type',
        'target_id',
        'owner_type',
        'before_json',
        'after_json',
        'ip_address',
        'user_agent',
        'created_at',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'actor_id' => 'integer',
        'before_json' => 'array',
        'after_json' => 'array',
        'created_at' => 'datetime',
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
