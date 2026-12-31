<?php

namespace App\Models\Admin;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;

class LeadRadarBatch extends Model
{
    public const MODE_SALES = 'sales';

    /** @var string */
    protected $table = 'lead_radar_batches';

    /** @var array<int, string> */
    protected $fillable = [
        'source',
        'batch_key',
        'title',
        'origin_source',
        'mode',
        'target_count',
        'delivered_count',
        'contactable_count',
        'hold_count',
        'shortfall_count',
        'budget_used',
        'budget_limit',
        'reasons_json',
        'summary_json',
        'is_withdrawn',
        'batch_created_at',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'target_count' => 'integer',
        'delivered_count' => 'integer',
        'contactable_count' => 'integer',
        'hold_count' => 'integer',
        'shortfall_count' => 'integer',
        'budget_used' => 'integer',
        'budget_limit' => 'integer',
        'reasons_json' => 'array',
        'summary_json' => 'array',
        'is_withdrawn' => 'boolean',
        'batch_created_at' => 'datetime',
    ];

    /**
     * 判断批次是否属于公开可展示的正式获客批次。
     *
     * @return bool
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function isPublicBatch(): bool
    {
        return ! $this->is_withdrawn && $this->mode === self::MODE_SALES;
    }

    /**
     * 统一按应用时区格式化序列化日期字符串。
     *
     * @param DateTimeInterface $date
     * @return string
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/30
     */
    protected function serializeDate(DateTimeInterface $date): string
    {
        return $date->format('Y-m-d H:i:s');
    }
}
