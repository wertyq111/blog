<?php

namespace App\Models\Admin;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;

class LeadRadarPending extends Model
{
    public const VISIBILITY_PUBLIC = 'public';
    public const VISIBILITY_PRIVATE = 'private';

    /** @var string */
    protected $table = 'lead_radar_pending';

    /** @var array<int, string> */
    protected $fillable = [
        'source',
        'batch_key',
        'visibility',
        'sub_id',
        'shop_en',
        'shop_url',
        'commodity',
        'member_level',
        'reason',
        'checked_date',
        'retry_date',
        'checked_urls_json',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'checked_urls_json' => 'array',
    ];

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
