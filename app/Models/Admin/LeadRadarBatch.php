<?php

namespace App\Models\Admin;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;

class LeadRadarBatch extends Model
{
    public const MODE_SALES = 'sales';
    public const VISIBILITY_PUBLIC = 'public';
    public const VISIBILITY_PRIVATE = 'private';

    /** @var string */
    protected $table = 'lead_radar_batches';

    /** @var array<int, string> */
    protected $fillable = [
        'source',
        'batch_key',
        'task_id',
        'title',
        'origin_source',
        'mode',
        'visibility',
        'target_count',
        'delivered_count',
        'contactable_count',
        'hold_count',
        'shortfall_count',
        'shortfall_reason',
        'budget_used',
        'budget_limit',
        'reasons_json',
        'summary_json',
        'is_withdrawn',
        'sync_chunks_total',
        'sync_chunks_acked_json',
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
        'sync_chunks_total' => 'integer',
        'sync_chunks_acked_json' => 'array',
        'batch_created_at' => 'datetime',
    ];

    /**
     * 判断批次是否属于面向公众可展示的正式获客批次（严格排除已撤回与私有批次）。
     *
     * @return bool
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function isPublicBatch(): bool
    {
        return ! $this->is_withdrawn
            && $this->mode === self::MODE_SALES
            && ! $this->isPrivate();
    }

    /**
     * 判断批次是否属于岛主鉴权视角可查看的正式获客批次（包含授权可见的私有任务批次）。
     *
     * @return bool
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function isOwnerSalesBatch(): bool
    {
        return ! $this->is_withdrawn && $this->mode === self::MODE_SALES;
    }

    /**
     * 判断批次是否处于私有隔离状态。
     *
     * @return bool
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function isPrivate(): bool
    {
        return ($this->visibility ?? self::VISIBILITY_PUBLIC) === self::VISIBILITY_PRIVATE;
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
