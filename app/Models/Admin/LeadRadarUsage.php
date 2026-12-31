<?php

namespace App\Models\Admin;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;

class LeadRadarUsage extends Model
{
    /** @var string */
    protected $table = 'lead_radar_usage';

    /** @var array<int, string> */
    protected $fillable = [
        'usage_id',
        'task_id',
        'parse_id',
        'provider',
        'owner_type',
        'account_id',
        'key_version',
        'stage',
        'model',
        'request_count',
        'provider_credits_used',
        'input_tokens',
        'output_tokens',
        'latency_ms',
        'status',
        'reconciliation_status',
        'error_code',
        'provider_request_id',
        'estimated_cost',
        'cost_currency',
        'pricing_basis',
        'recorded_at',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'key_version' => 'integer',
        'request_count' => 'integer',
        'provider_credits_used' => 'float',
        'input_tokens' => 'integer',
        'output_tokens' => 'integer',
        'latency_ms' => 'integer',
        'estimated_cost' => 'float',
        'recorded_at' => 'datetime',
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
